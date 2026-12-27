<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\CycleDeadlines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

class EvaluationListTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    private PerformanceCycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->scorer('clerk1');
        $this->cycle = $this->started();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function list(string $as, string $view, string $more = ''): TestResponse
    {
        Sanctum::actingAs($this->accountOf($this->people[$as]));

        return $this->getJson("/api/performance/evaluations?view={$view}{$more}")->assertOk();
    }

    /** @return array<int, string> the fixture's names for the people on the page */
    private function names(TestResponse $response): array
    {
        $names = collect($this->people)->map(fn ($person): int => $person->id)->flip();

        return array_map(static fn (array $row): string => $names[$row['employee']['id']], $response->json('data'));
    }

    public function test_a_manager_sees_their_own_people(): void
    {
        $response = $this->list('headA1', 'to_enter');
        $this->assertSame(['staff', 'staff2'], $this->names($response));
        $this->assertSame(2, $response->json('meta.total'));
        $this->assertSame([
            'id'           => $this->evaluationOf('staff')->id,
            'cycle'        => ['id' => $this->cycle->id, 'label' => 'الربع الأول 2027'],
            'due_on'       => '2027-04-13',
            'late'         => false,
            'employee'     => ['id' => $this->people['staff']->id, 'full_name' => $this->people['staff']->full_name, 'employee_number' => $this->people['staff']->employee_number],
            'unit'         => ['id' => $this->units['a1']->id, 'name' => $this->units['a1']->name],
            'job_title'    => $response->json('data.0.job_title'),
            'has_draft'    => false,
            'submitted_at' => null,
            'submitted_by' => null,
            'passed_up'    => false,
        ], $response->json('data.0'));

        $this->assertSame([], $this->names($this->list('headB', 'to_enter')));
        $this->assertSame(['headA', 'hrHead', 'headB'], $this->names($this->list('gm', 'to_enter')));
    }

    public function test_late_ones_pass_up_the_tree(): void
    {
        $this->today('2027-04-14');

        $response = $this->list('headA', 'to_enter');
        $this->assertSame(['headA1', 'staff', 'staff2'], $this->names($response));
        $this->assertSame([false, true, true], array_column($response->json('data'), 'passed_up'));
        $this->assertSame([true, true, true], array_column($response->json('data'), 'late'));

        app(CycleDeadlines::class)->extend($this->cycle, $this->units['a']->id, '2027-04-20', 'إجازات', $this->accountOf($this->people['gm']));
        $extended = $this->list('headA', 'to_enter');
        $this->assertSame(['headA1'], $this->names($extended));
        $this->assertSame(['2027-04-20', false], [$extended->json('data.0.due_on'), $extended->json('data.0.late')]);
    }

    public function test_hrs_grid_holds_proposals_and_drafts(): void
    {
        $this->attend($this->people['staff'], ['2027-01-04']);
        $this->list('clerk1', 'hr_entry');
        $this->putJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}/parts/hr", ['scores' => [6 => ['score' => 5, 'reason' => 'ملف كامل']]])->assertOk();
        Sanctum::actingAs($this->accountOf($this->people['headA1']));
        $this->putJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}/parts/manager", ['scores' => [2 => ['score' => 1, 'reason' => 'سرّ المدير']]])->assertOk();

        $response = $this->list('clerk1', 'hr_entry');
        $this->assertEqualsCanonicalizing(['headA', 'headA1', 'staff', 'staff2', 'headB', 'headPerf', 'clerk2'], $this->names($response));

        $rows = collect($response->json('data'))->keyBy('employee.id');
        $staff = $rows[$this->people['staff']->id];
        $this->assertTrue($staff['has_draft']);
        $this->assertFalse($rows[$this->people['staff2']->id]['has_draft']);
        $this->assertArrayNotHasKey('passed_up', $staff);
        $this->assertSame([1, 2, 6], array_column($staff['scores'], 'criterion'));
        $this->assertSame([4, 1], [$staff['scores'][0]['proposed'], $staff['scores'][0]['figures']['absences']]);
        $this->assertArrayNotHasKey('days', $staff['scores'][0]['figures']);
        $this->assertArrayNotHasKey('evidence', $staff['scores'][0]);
        $this->assertNull($staff['scores'][1]['score']);
        $this->assertSame([5, 'ملف كامل'], [$staff['scores'][2]['score'], $staff['scores'][2]['reason']]);
        $this->assertStringNotContainsString('سرّ المدير', json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        foreach ($rows as $row) {
            $this->assertNotNull($row['scores'][0]['proposed']);
        }
    }

    public function test_hrs_manager_has_an_empty_grid(): void
    {
        $this->scorer('hrHead');

        $this->assertSame([], $this->names($this->list('hrHead', 'hr_entry')));
        $this->assertSame([], $this->names($this->list('staff', 'hr_entry')));
    }

    public function test_lists_never_hold_the_caller(): void
    {
        foreach (array_keys($this->people) as $person) {
            $this->scorer($person);
        }
        foreach (['2027-04-03', '2027-04-14'] as $date) {
            $this->today($date);
            foreach (array_keys($this->people) as $person) {
                foreach (['to_enter', 'hr_entry'] as $view) {
                    $this->assertNotContains($person, $this->names($this->list($person, $view)));
                }
            }
        }
    }

    public function test_submitted_parts_move_to_the_other_state(): void
    {
        $this->evaluationOf('staff')->update(['manager_submitted_by' => $this->people['headA1']->id, 'manager_submitted_at' => now(), 'hr_submitted_by' => $this->people['clerk2']->id, 'hr_submitted_at' => now()]);

        $this->assertSame(['staff2'], $this->names($this->list('headA1', 'to_enter')));
        $mine = $this->list('headA1', 'to_enter', '&state=submitted');
        $this->assertSame(['staff'], $this->names($mine));
        $this->assertNotNull($mine->json('data.0.submitted_at'));

        // What another scorer submitted too: HR's part is the scorers' together.
        $this->assertNotContains('staff', $this->names($this->list('clerk1', 'hr_entry')));
        $this->assertSame(['staff'], $this->names($this->list('clerk1', 'hr_entry', '&state=submitted')));
        // And their own submission, permission or none.
        $this->assertSame(['staff'], $this->names($this->list('clerk2', 'hr_entry', '&state=submitted')));
    }

    public function test_filters_and_totals_agree(): void
    {
        $page = $this->list('clerk1', 'hr_entry', '&per_page=2');
        $this->assertCount(2, $page->json('data'));
        $this->assertSame([7, 4], [$page->json('meta.total'), $page->json('meta.last_page')]);

        $this->assertSame(['headA', 'headA1', 'staff', 'staff2'], $this->names($this->list('clerk1', 'hr_entry', "&division_id={$this->units['a']->id}")));
        $this->assertSame(['headB'], $this->names($this->list('clerk1', 'hr_entry', '&search='.$this->people['headB']->employee_number)));
        $this->assertSame([], $this->names($this->list('clerk1', 'hr_entry', '&cycle_id=999')));
        $this->assertCount(7, $this->list('clerk1', 'hr_entry', "&cycle_id={$this->cycle->id}")->json('data'));

        $this->getJson('/api/performance/evaluations')->assertUnprocessable()->assertJsonValidationErrors('view');
        $this->getJson('/api/performance/evaluations?view=everything')->assertUnprocessable();
        $this->getJson('/api/performance/evaluations?view=to_enter&state=x')->assertUnprocessable();
    }

    public function test_the_grid_costs_a_fixed_number_of_queries(): void
    {
        $count = function (int $perPage, string $state = 'open'): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertCount($perPage, $this->list('clerk1', 'hr_entry', "&per_page={$perPage}&state={$state}")->json('data'));

            return count(DB::getQueryLog());
        };
        $count(3);

        $this->assertLessThanOrEqual($count(3) + 3, $count(7));

        // Submitted, each row naming who did it.
        PerformanceEvaluation::query()->where('cycle_id', $this->cycle->id)->whereKeyNot($this->evaluationOf('clerk1')->id)
            ->update(['hr_submitted_by' => $this->people['clerk2']->id, 'hr_submitted_at' => now()]);
        $count(3, 'submitted');
        $this->assertLessThanOrEqual($count(3, 'submitted') + 3, $count(7, 'submitted'));
    }

    public function test_hrs_filters_hold_their_cycles_and_divisions(): void
    {
        $this->cycle([], 2027, 2);
        Sanctum::actingAs($this->accountOf($this->people['clerk1']));

        $filters = $this->getJson('/api/performance/evaluations/filters?view=hr_entry')->assertOk();
        $this->assertSame([$this->cycle->id], array_column($filters->json('data.cycles'), 'id'));
        $this->assertSame([2, 'إدخال التقييمات', 'الربع الأول 2027'], [
            $filters->json('data.cycles.0.status'), $filters->json('data.cycles.0.status_label'), $filters->json('data.cycles.0.label'),
        ]);
        $this->assertEqualsCanonicalizing([$this->units['a']->id, $this->units['b']->id, $this->units['hr']->id], array_column($filters->json('data.divisions'), 'id'));
        $this->assertContains('وحدة HR', array_column($filters->json('data.divisions'), 'name'));

        $this->assertCount(3, $this->getJson("/api/performance/evaluations/filters?view=hr_entry&cycle_id={$this->cycle->id}")->json('data.divisions'));
        $this->getJson('/api/performance/evaluations/filters?view=hr_entry&cycle_id=999')->assertOk()->assertJsonPath('data.divisions', []);
        $this->getJson('/api/performance/evaluations/filters')->assertUnprocessable()->assertJsonValidationErrors('view');
        $this->getJson('/api/performance/evaluations/filters?view=other')->assertUnprocessable()->assertJsonValidationErrors('view');

        // What they submitted keeps its cycle among the filters.
        PerformanceEvaluation::query()->where('cycle_id', $this->cycle->id)->whereKeyNot($this->evaluationOf('clerk1')->id)
            ->update(['hr_submitted_by' => $this->people['clerk1']->id, 'hr_submitted_at' => now()]);
        $this->assertSame([$this->cycle->id], array_column($this->getJson('/api/performance/evaluations/filters?view=hr_entry')->json('data.cycles'), 'id'));
    }

    public function test_a_scoped_scorer_gets_only_their_units(): void
    {
        $this->grant($this->accountOf($this->people['clerk2']), 'performance.evaluations.score', $this->units['hr']);
        Sanctum::actingAs($this->accountOf($this->people['clerk2']));

        $filters = $this->getJson('/api/performance/evaluations/filters?view=hr_entry')->assertOk();
        $this->assertSame([$this->units['hr']->id], array_column($filters->json('data.divisions'), 'id'));
        $this->assertSame([$this->cycle->id], array_column($filters->json('data.cycles'), 'id'));

        Sanctum::actingAs($this->accountOf($this->people['staff']));
        $this->assertSame(['cycles' => [], 'divisions' => []], $this->getJson('/api/performance/evaluations/filters?view=hr_entry')->assertOk()->json('data'));
    }

    public function test_a_managers_filters_hold_their_cycles_and_divisions(): void
    {
        Sanctum::actingAs($this->accountOf($this->people['headA1']));
        $filters = $this->getJson('/api/performance/evaluations/filters?view=to_enter')->assertOk();
        $this->assertSame([$this->cycle->id], array_column($filters->json('data.cycles'), 'id'));
        $this->assertSame([$this->units['a']->id], array_column($filters->json('data.divisions'), 'id'));

        // What they submitted keeps its cycle.
        PerformanceEvaluation::query()->where('evaluator_id', $this->people['headA1']->id)
            ->update(['manager_submitted_by' => $this->people['headA1']->id, 'manager_submitted_at' => now()]);
        $this->assertSame([$this->cycle->id], array_column($this->getJson('/api/performance/evaluations/filters?view=to_enter')->json('data.cycles'), 'id'));

        Sanctum::actingAs($this->accountOf($this->people['staff']));
        $this->assertSame(['cycles' => [], 'divisions' => []], $this->getJson('/api/performance/evaluations/filters?view=to_enter')->json('data'));
        $this->getJson('/api/performance/evaluations/filters?view=other')->assertUnprocessable()->assertJsonValidationErrors('view');
    }

    public function test_rows_say_who_submitted(): void
    {
        $this->evaluationOf('staff')->update(['hr_submitted_by' => $this->people['clerk2']->id, 'hr_submitted_at' => now()]);

        $row = $this->list('clerk1', 'hr_entry', '&state=submitted')->json('data.0');
        $this->assertSame($this->people['clerk2']->id, $row['submitted_by']['id']);
        $this->assertSame($this->people['clerk2']->employee_number, $row['submitted_by']['employee_number']);
        $this->assertNull($this->list('clerk1', 'hr_entry')->json('data.0.submitted_by'));

        $this->evaluationOf('staff')->update(['manager_submitted_by' => $this->people['headA1']->id, 'manager_submitted_at' => now()]);
        $this->assertSame($this->people['headA1']->id, $this->list('headA1', 'to_enter', '&state=submitted')->json('data.0.submitted_by.id'));
    }

    public function test_progress_counts_parts(): void
    {
        $this->evaluationOf('staff')->update(['manager_submitted_by' => $this->people['headA1']->id, 'manager_submitted_at' => now()]);
        $this->actingAsUserWithPermissions(['performance.cycles.manage']);

        $progress = $this->getJson("/api/performance/cycles/{$this->cycle->id}")->assertOk()->json('data.progress');

        // HR's manager's evaluation asks HR for nothing.
        $this->assertSame(['manager' => ['submitted' => 1, 'total' => 9], 'hr' => ['submitted' => 0, 'total' => 8]], $progress['parts']);
        $divisions = collect($progress['divisions'])->keyBy('id');
        $this->assertSame(['manager' => ['submitted' => 1, 'total' => 4], 'hr' => ['submitted' => 0, 'total' => 4]], $divisions[$this->units['a']->id]['parts']);
        $this->assertSame(['manager' => ['submitted' => 0, 'total' => 4], 'hr' => ['submitted' => 0, 'total' => 3]], $divisions[$this->units['hr']->id]['parts']);
        $this->assertStringNotContainsString($this->people['staff']->full_name, json_encode($progress, JSON_UNESCAPED_UNICODE));
        $this->assertSame(9, PerformanceEvaluation::query()->count());
    }
}
