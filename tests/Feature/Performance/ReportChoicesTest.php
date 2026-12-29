<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\Reports\ReportReach;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** What the reports' and the board's pickers offer: only what their reader reaches. */
class ReportChoicesTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRoute();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    public function test_a_manager_is_offered_only_whom_they_reach(): void
    {
        $response = $this->choices('headA')->assertOk()
            ->assertJsonPath('data.quarters', [['year' => 2027, 'quarter' => 1, 'label' => 'الربع الأول 2027', 'closed' => false]]);
        $this->assertSame([$this->units['a']->id, $this->units['a1']->id], $this->ids($response, 'units'));
        $this->assertEqualsCanonicalizing([$this->id('headA1'), $this->id('staff'), $this->id('staff2')], $this->ids($response, 'people'));

        $this->assertSame([$this->units['a1']->id], $this->ids($this->choices('headA1'), 'units'));
    }

    public function test_a_quarter_is_closed_once_something_in_it_is(): void
    {
        $this->publish('staff');
        $this->secondQuarter([]);

        $this->assertSame([[2, false], [1, true]], array_map(static fn (array $q): array => [$q['quarter'], $q['closed']], $this->choices('headA1')->json('data.quarters')));
        // Closed for whoever reaches that result only.
        $this->assertSame([false, false], array_column($this->choices('headPerf')->json('data.quarters'), 'closed'));
    }

    public function test_a_quarter_closed_without_a_result_counts(): void
    {
        $this->toApproval('staff', notAvailable: [7, 8]);
        $this->assertSame(EvaluationStatus::NotIssued, $this->statusOf('staff'));

        $this->assertSame([true], array_column($this->choices('headA1')->json('data.quarters'), 'closed'));
    }

    public function test_the_units_offered_are_the_units_reported(): void
    {
        $this->publish('staff');
        $this->units['a1']->delete();
        Sanctum::actingAs($this->user('gm'));
        $reported = array_column($this->getJson('/api/performance/reports/units?year=2027&quarter=1')->json('data.units'), 'unit');

        $this->assertSame($reported, $this->choices('gm')->json('data.units'));
        $this->assertContains(['id' => $this->units['a1']->id, 'name' => 'وحدة A1', 'parent_id' => $this->units['a']->id, 'dissolved' => true], $reported);
    }

    public function test_a_reader_with_nobody_yet_is_offered_nothing(): void
    {
        $this->choices('headB')->assertOk()->assertJsonPath('data', ['quarters' => [], 'units' => [], 'people' => []]);
        $this->choices('headB', 'monthly')->assertOk()->assertJsonPath('data', ['units' => []]);
    }

    public function test_the_board_offers_todays_units(): void
    {
        Employee::findOrFail($this->id('staff'))->update(['department_id' => $this->units['b']->id]);

        $this->assertSame([$this->units['b']->id], $this->ids($this->choices('headB', 'monthly')->assertOk(), 'units'));
        $this->assertSame([], $this->ids($this->choices('headB'), 'units'));
    }

    /** The board's months run from January 2026 to this one. */
    public function test_the_board_offers_no_unit_that_none_of_its_months_shows(): void
    {
        $this->person($this->units['b'])->delete();
        $this->person($this->units['b'], ['status' => EmployeeStatus::Terminated, 'termination_date' => '2025-12-31']);
        $this->person($this->units['b'], ['hire_date' => '2030-01-01']);
        $this->assertSame([], $this->ids($this->choices('headB', 'monthly')->assertOk(), 'units'));

        $this->person($this->units['b'], ['status' => EmployeeStatus::Terminated, 'termination_date' => '2026-01-01']);
        $this->assertSame([$this->units['b']->id], $this->ids($this->choices('headB', 'monthly'), 'units'));
    }

    public function test_the_permission_offers_its_own_unit_only(): void
    {
        $this->grant($this->user('clerk2'), ReportReach::PERMISSION, $this->units['a1']);

        $response = $this->choices('clerk2')->assertOk();
        $this->assertSame([$this->units['a1']->id], $this->ids($response, 'units'));
        $this->assertEqualsCanonicalizing([$this->id('headA1'), $this->id('staff'), $this->id('staff2')], $this->ids($response, 'people'));
        $this->assertSame([$this->units['a1']->id], $this->ids($this->choices('clerk2', 'monthly')->assertOk(), 'units'));
    }

    public function test_whoever_reads_everyone_is_not_offered_themselves(): void
    {
        $evaluated = PerformanceEvaluation::query()->pluck('employee_id')->all();
        $this->assertContains($this->id('hrHead'), $evaluated);

        foreach (['gm', 'hrHead'] as $reader) {
            $this->assertEqualsCanonicalizing(array_values(array_diff($evaluated, [$this->id($reader)])), $this->ids($this->choices($reader), 'people'));
        }
    }

    public function test_whoever_reads_no_report_is_offered_none(): void
    {
        $this->choices('staff')->assertForbidden()->assertJsonPath('message', ReportReach::CANNOT);
        $this->choices('staff', 'monthly')->assertForbidden();
    }

    public function test_the_choices_cost_the_same_for_ten_and_for_sixteen(): void
    {
        $this->publish('staff');
        $few = [$this->queries('reports'), $this->queries('monthly')];

        foreach (['staff2', 'headA1', 'headB'] as $person) {
            $this->publish($person);
        }
        foreach (range(1, 6) as $more) {
            $this->person($this->units['hrp']);
        }

        $this->assertSame($few, [$this->queries('reports'), $this->queries('monthly')]);
    }

    private function choices(string $as, string $of = 'reports'): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/{$of}/filters");
    }

    /** @return list<int> */
    private function ids(TestResponse $response, string $key): array
    {
        return array_column($response->json("data.{$key}"), 'id');
    }

    private function id(string $person): int
    {
        return $this->people[$person]->id;
    }

    private function queries(string $of): int
    {
        $this->choices('gm', $of)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->choices('gm', $of)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
