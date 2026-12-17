<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\JobTitle;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Services\CycleStart;
use App\Modules\Performance\Support\PerformanceRules;
use App\Modules\Performance\Support\Weights;
use App\Modules\Scheduling\Models\OfficialHoliday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** Starting entry (evaluation design §7, §7.1): one evaluation each, or the reason there is none. */
class CycleStartTest extends TestCase
{
    use PerformanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->actingAsUserWithPermissions(['performance.cycles.manage', 'performance.templates.manage']);
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function start(PerformanceCycle $cycle): TestResponse
    {
        return $this->postJson("/api/performance/cycles/{$cycle->id}/start");
    }

    private function evaluationOf(Employee $employee): PerformanceEvaluation
    {
        return PerformanceEvaluation::where('employee_id', $employee->id)->sole();
    }

    private function assertNotIssued(NotIssuedReason $reason, Employee $employee): void
    {
        $evaluation = $this->evaluationOf($employee);
        $this->assertSame([EvaluationStatus::NotIssued, $reason], [$evaluation->status, $evaluation->not_issued_reason]);
    }

    public function test_starting_creates_one_evaluation_each(): void
    {
        $cycle = $this->cycle();

        $this->start($cycle)->assertOk()
            ->assertJsonPath('message', 'بدأ إدخال التقييمات.')
            ->assertJsonPath('data.status', 2)
            ->assertJsonPath('data.entry_due_on', '2027-04-13');

        $cycle->refresh();
        $this->assertSame(PerformanceRuleVersion::sole()->id, $cycle->rule_version_id);
        $this->assertNotNull($cycle->entry_started_at);
        $this->assertSame(count($this->people) - 1, $cycle->evaluations()->count());
        $this->assertFalse(PerformanceEvaluation::where('employee_id', $this->people['gm']->id)->exists());

        $staff = $this->evaluationOf($this->people['staff']);
        $this->assertSame([EvaluationStatus::Entry, null], [$staff->status, $staff->not_issued_reason]);
        $this->assertSame(
            [$this->units['a1']->id, $this->units['a']->id, $this->people['headA1']->id, 77, 0, '100.00', '2027-01-01', '2027-03-31'],
            [$staff->department_id, $staff->division_id, $staff->evaluator_id, $staff->scheduled_days, $staff->leave_days, $staff->work_share,
                $staff->employed_from->toDateString(), $staff->employed_to->toDateString()],
        );
        $this->assertSame(PerformanceTemplate::sole()->versions()->sole()->id, $staff->template_version_id);

        $headB = $this->evaluationOf($this->people['headB']);
        $this->assertSame([$this->units['b']->id, $this->people['gm']->id], [$headB->division_id, $headB->evaluator_id]);
    }

    public function test_those_not_evaluated_are_closed_with_the_reason(): void
    {
        $unit = $this->units['a1'];
        $suspended = $this->person($unit, ['status' => EmployeeStatus::Suspended]);
        $unplaced = $this->person(null);
        $late = $this->person($unit, ['hire_date' => '2027-03-01']);
        $both = $this->person($unit, ['hire_date' => '2027-03-01', 'status' => EmployeeStatus::Suspended]);
        $lateUnplaced = $this->person(null, ['hire_date' => '2027-03-01']);

        $this->start($this->cycle())->assertOk();

        $this->assertNotIssued(NotIssuedReason::Suspended, $suspended);
        $this->assertNotIssued(NotIssuedReason::NoManager, $unplaced);
        $this->assertNotIssued(NotIssuedReason::NotEnoughDays, $late);
        $this->assertNotIssued(NotIssuedReason::Suspended, $both);
        $this->assertNotIssued(NotIssuedReason::NoManager, $lateUnplaced);
    }

    public function test_a_leaver_with_enough_days_is_evaluated(): void
    {
        $left = $this->person($this->units['a1'], ['status' => EmployeeStatus::Terminated, 'termination_date' => '2027-03-15']);

        $this->start($this->cycle())->assertOk();

        $evaluation = $this->evaluationOf($left);
        $this->assertSame([EvaluationStatus::Entry, '82.22', '2027-03-15'], [$evaluation->status, $evaluation->work_share, $evaluation->employed_to->toDateString()]);
    }

    public function test_it_is_refused_before_the_quarter_ends(): void
    {
        $cycle = $this->cycle();

        $this->today('2027-03-31');
        $this->start($cycle)->assertUnprocessable()->assertJsonPath('message', 'لا يبدأ التقييم قبل انتهاء الربع.');
        $this->assertSame(0, PerformanceEvaluation::count());

        $this->today('2027-04-01');
        $this->start($cycle)->assertOk()->assertJsonPath('data.entry_due_on', '2027-04-11');
    }

    public function test_starting_twice_creates_one_set(): void
    {
        $cycle = $this->cycle();
        $stale = PerformanceCycle::findOrFail($cycle->id);
        $this->start($cycle)->assertOk();
        $count = PerformanceEvaluation::count();

        $this->start($cycle)->assertUnprocessable()->assertJsonPath('message', 'بدأ إدخال هذه الدورة من قبل.');

        try {
            app(CycleStart::class)->start($stale);
            $this->fail('A cycle read before it started was started again.');
        } catch (PerformanceException $refused) {
            $this->assertSame('بدأ إدخال هذه الدورة من قبل.', $refused->getMessage());
        }
        $this->assertSame($count, PerformanceEvaluation::count());
    }

    public function test_a_cycle_with_nobody_in_it_is_refused(): void
    {
        $cycle = $this->cycle([$this->units['bod']]);

        $this->start($cycle)->assertUnprocessable()->assertJsonPath('message', 'لا موظفين في هذه الدورة.');
        $this->assertSame(1, $cycle->fresh()->status->value);
    }

    public function test_a_cycle_where_nobody_is_evaluated_completes_at_once(): void
    {
        $this->people['headB']->update(['status' => EmployeeStatus::Suspended]);

        $this->start($this->cycle([$this->units['b']]))->assertOk()
            ->assertJsonPath('message', 'لا أحد يُقيَّم في هذه الدورة، فاكتملت.')
            ->assertJsonPath('data.status', 3);
        $this->assertNotIssued(NotIssuedReason::Suspended, $this->people['headB']);
    }

    public function test_the_quarters_own_rules_decide(): void
    {
        $late = $this->person($this->units['a1'], ['hire_date' => '2027-03-01']);
        // 31 of 90 days = 34.44%.
        PerformanceRuleVersion::sole()->update(['rules' => ['min_day_share' => 34, 'entry_days' => 3] + PerformanceRules::defaults()->toArray()]);

        $this->start($this->cycle())->assertOk()->assertJsonPath('data.entry_due_on', '2027-04-06');
        $this->assertSame(EvaluationStatus::Entry, $this->evaluationOf($late)->status);
    }

    public function test_a_started_cycle_keeps_its_versions(): void
    {
        $cycle = $this->cycle();
        $this->start($cycle)->assertOk();
        $rows = fn (): array => PerformanceEvaluation::orderBy('id')->get()->map->getAttributes()->all();
        [$before, $rules] = [$rows(), $cycle->fresh()->rule_version_id];

        $template = PerformanceTemplate::sole();
        $this->postJson("/api/performance/templates/{$template->id}/versions", ['year' => 2027, 'quarter' => 2, 'weights' => [1 => 25, 8 => 0] + Weights::DEFAULT])->assertCreated();
        $this->postJson('/api/performance/rules', ['year' => 2027, 'quarter' => 2, 'rules' => ['min_day_share' => 90] + PerformanceRules::defaults()->toArray()])->assertCreated();
        $this->people['staff']->update(['department_id' => $this->units['b']->id]);
        $this->units['a1']->update(['manager_id' => $this->people['staff2']->id]);
        OfficialHoliday::create(['name' => 'عطلة', 'starts_on' => '2027-01-02', 'ends_on' => '2027-01-03']);

        $this->assertSame($before, $rows());
        $this->assertSame($rules, $cycle->fresh()->rule_version_id);
    }

    public function test_each_job_title_gets_its_template(): void
    {
        $engineer = JobTitle::create(['name' => 'مهندس'])->id;
        $this->today('2027-01-02');
        $this->people['staff']->update(['job_title_id' => $engineer]);
        $this->today('2027-04-03');
        $template = $this->postJson('/api/performance/templates', ['name' => 'مكتبي', 'job_title_ids' => [$engineer], 'weights' => [4 => 25, 8 => 0] + Weights::DEFAULT])
            ->assertCreated()->json('data');

        $this->start($this->cycle())->assertOk();

        $staff = $this->evaluationOf($this->people['staff']);
        $this->assertSame([$engineer, $template['versions'][0]['id']], [$staff->job_title_id, $staff->template_version_id]);
        $this->assertNotSame($staff->template_version_id, $this->evaluationOf($this->people['staff2'])->template_version_id);

        $this->deleteJson("/api/performance/templates/{$template['id']}")
            ->assertUnprocessable()->assertJsonPath('message', 'استُعمل هذا القالب في تقييمات، فلا يُحذف.');
    }

    public function test_progress_counts_by_division(): void
    {
        $this->people['staff']->update(['status' => EmployeeStatus::Suspended]);
        $this->person(null);
        $cycle = $this->cycle();
        $this->getJson("/api/performance/cycles/{$cycle->id}")->assertOk()->assertJsonPath('data.progress', null);
        $this->start($cycle)->assertOk();

        $response = $this->getJson("/api/performance/cycles/{$cycle->id}")->assertOk()
            ->assertJsonPath('data.progress.total', 10)
            ->assertJsonPath('data.progress.by_status', ['1' => 8, '2' => 0, '3' => 0, '4' => 0, '5' => 0, '6' => 2])
            ->assertJsonCount(4, 'data.progress.divisions')
            ->assertJsonPath('data.progress.divisions.0', [
                'id' => $this->units['a']->id, 'name' => 'وحدة A', 'due_on' => '2027-04-13', 'total' => 4,
                'by_status' => ['1' => 3, '2' => 0, '3' => 0, '4' => 0, '5' => 0, '6' => 1],
                'parts' => ['manager' => ['submitted' => 0, 'total' => 3], 'hr' => ['submitted' => 0, 'total' => 3]],
            ])
            // Those with no unit come last.
            ->assertJsonPath('data.progress.divisions.3.id', null)
            ->assertJsonPath('data.progress.divisions.3.total', 1);

        $this->assertStringNotContainsString($this->people['staff']->employee_number, $response->getContent());
        $this->assertArrayNotHasKey('progress', $this->getJson('/api/performance/cycles')->json('data.0'));
    }

    public function test_starting_needs_the_permission(): void
    {
        $cycle = $this->cycle();
        $this->actingAsUserWithPermissions(['performance.templates.manage']);

        $this->start($cycle)->assertForbidden();
        $this->postJson("/api/performance/cycles/{$cycle->id}/extensions", [])->assertForbidden();
    }
}
