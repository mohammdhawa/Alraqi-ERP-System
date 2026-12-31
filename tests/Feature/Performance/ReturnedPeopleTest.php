<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Services\EmployeeReturns;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\CyclePeople;
use App\Modules\Performance\Services\QuarterDays;
use App\Modules\Performance\Services\Reports\ReportChoices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\HR\Separations\SeparationFixtures;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** Someone who left and came back is evaluated once, on the days they worked (end-of-service design §10). */
class ReturnedPeopleTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures, SeparationFixtures {
        RouteFixtures::accountOf insteadof SeparationFixtures;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->scorer('clerk1');
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** One of the fixture's people, who left and came back; their account is on again. */
    private function comesBack(string $person, string $lastDay, string $back, ?string $unit = null): void
    {
        $employee = $this->people[$person]->refresh();
        $this->leftOn($employee, $lastDay);
        if ($unit !== null) {
            DB::table('employees')->where('id', $employee->id)->update(['department_id' => $this->units[$unit]->id]);
            $employee->refresh();
        }
        $this->backOn($employee, $back);
        DB::table('users')->where('employee_id', $employee->id)->update(['is_active' => true]);
    }

    private function begin(): void
    {
        $this->cycle = $this->started();
    }

    /** @return list<mixed> */
    private function spanOf(PerformanceEvaluation $evaluation): array
    {
        return [$evaluation->status, $evaluation->employed_from->toDateString(), $evaluation->employed_to->toDateString(), $evaluation->scheduled_days, $evaluation->work_share];
    }

    /** @return array<string, mixed>|null */
    private function onBoard(string $person, string $month): ?array
    {
        Sanctum::actingAs($this->user('gm'));

        return collect($this->getJson("/api/performance/monthly?month={$month}")->assertOk()->json('data.people'))->firstWhere('employee.id', $this->people[$person]->id);
    }

    public function test_left_and_returned_in_one_quarter(): void
    {
        $this->comesBack('staff', '2027-01-31', '2027-03-01');
        $this->begin();

        // January's 26 scheduled days and March's 27; 31 and 31 days of 90.
        $evaluation = $this->evaluationOf('staff');
        $this->assertSame([EvaluationStatus::Entry, '2027-01-01', '2027-03-31', 53, '68.89'], $this->spanOf($evaluation));
        $this->assertSame($this->people['headA1']->id, $evaluation->evaluator_id);

        $figures = app(QuarterDays::class)->attendanceOf(collect([$evaluation]))[$evaluation->id];
        $this->assertSame(53, $figures->absences);
    }

    public function test_too_few_days_in_both(): void
    {
        $this->comesBack('staff', '2027-01-15', '2027-03-15');
        $this->begin();

        $evaluation = $this->evaluationOf('staff');
        $this->assertSame([EvaluationStatus::NotIssued, NotIssuedReason::NotEnoughDays, '35.56'], [$evaluation->status, $evaluation->not_issued_reason, $evaluation->work_share]);
    }

    public function test_the_quarter_before_the_return(): void
    {
        $this->comesBack('staff', '2027-02-28', '2027-04-02', unit: 'hrp');
        $this->begin();

        $evaluation = $this->evaluationOf('staff');
        $this->assertSame([EvaluationStatus::Entry, '2027-01-01', '2027-02-28', 50, '65.56'], $this->spanOf($evaluation));
        $this->assertSame([$this->units['a1']->id, $this->people['headA1']->id], [$evaluation->department_id, $evaluation->evaluator_id]);
    }

    public function test_a_quarter_wholly_between(): void
    {
        $this->comesBack('staff', '2026-12-15', '2027-04-02');
        $this->begin();

        $this->assertFalse(PerformanceEvaluation::query()->where('employee_id', $this->people['staff']->id)->exists());
        $this->assertFalse(app(CyclePeople::class)->for($this->cycle)->has($this->people['staff']->id));
        $this->assertNull($this->onBoard('staff', '2027-02'));
        $this->assertNotNull($this->onBoard('staff', '2026-12'));
        $this->assertNotNull($this->onBoard('staff', '2027-04'));
    }

    public function test_back_the_next_day_is_a_whole_quarter(): void
    {
        $this->comesBack('staff', '2027-02-10', '2027-02-11');
        $this->begin();

        $this->assertSame([EvaluationStatus::Entry, '2027-01-01', '2027-03-31', 77, '100.00'], $this->spanOf($this->evaluationOf('staff')));
        $this->assertSame($this->spanOf($this->evaluationOf('staff2')), $this->spanOf($this->evaluationOf('staff')));
    }

    public function test_the_monthly_board(): void
    {
        $this->comesBack('staff', '2027-03-05', '2027-03-20');
        foreach (['2027-03-04', '2027-03-10', '2027-03-21'] as $due) {
            $this->dueTask($this->people['staff'], $due);
        }

        $row = $this->onBoard('staff', '2027-03');
        $this->assertSame(
            ['2027-03-01', '2027-03-31', 15, 15, 2],
            [$row['from'], $row['to'], $row['attendance']['scheduled_days'], $row['attendance']['absences'], $row['tasks']['counted']],
        );
        $this->assertContains($this->units['a1']->id, array_column(app(ReportChoices::class)->monthly($this->user('gm'))['units'], 'id'));
    }

    /** Deleted after coming back: a deletion is no last day, so only the period that has one counts. */
    public function test_a_returner_since_deleted(): void
    {
        $this->comesBack('staff', '2027-01-31', '2027-03-01');
        $this->people['staff']->refresh()->delete();

        $person = app(CyclePeople::class)->for($this->cycle())[$this->people['staff']->id];
        $this->assertSame(['2027-01-01', '2027-01-31', 31], [$person->from, $person->to, $person->days]);
    }

    public function test_an_evaluation_already_there_stays(): void
    {
        $this->begin();
        $this->publish('staff');
        $rows = fn (): array => array_map(
            static fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            ['performance_evaluations', 'performance_evaluation_versions'],
        );
        $before = $rows();
        $staff = $this->people['staff']->refresh();
        $this->leftOn($staff, '2027-04-01');

        app(EmployeeReturns::class)->return($staff, '2027-04-03', ['department_id' => $this->units['hrp']->id], $this->user('clerk1'));

        $this->assertSame($this->units['hrp']->id, $staff->fresh()->department_id);
        $this->assertSame($before, $rows());
    }
}
