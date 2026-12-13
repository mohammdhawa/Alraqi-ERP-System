<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * Who may assign, who reviews, who sees (tasks design §4).
 */
class TaskPeopleTest extends TestCase
{
    use RefreshDatabase;
    use TaskFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTasks();
    }

    protected function tearDown(): void
    {
        $this->tearDownTasks();
        parent::tearDown();
    }

    public function test_a_unit_manager_assigns_within_the_subtree_only(): void
    {
        $ids = $this->people()->assignable($this->people['headA'])->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->people['headA1']->id, $this->people['staff']->id, $this->people['staff2']->id], $ids);
        $this->assertTrue($this->people()->canAssign($this->people['headA'], $this->people['staff']));
        $this->assertFalse($this->people()->canAssign($this->people['headA'], $this->people['staffB']));
    }

    public function test_the_general_manager_assigns_to_anyone_but_themself(): void
    {
        $this->assertTrue($this->people()->canAssign($this->people['gm'], $this->people['staffB']));
        $this->assertTrue($this->people()->isGeneralManager($this->people['gm']));
        $this->assertFalse($this->people()->canAssign($this->people['gm'], $this->people['gm']));
    }

    public function test_someone_who_manages_no_unit_assigns_to_nobody(): void
    {
        $this->assertSame(0, $this->people()->assignable($this->people['staff'])->count());
        $this->assertFalse($this->people()->canAssign($this->people['staff'], $this->people['staff2']));
    }

    public function test_suspended_terminated_or_accountless_staff_are_not_assignable(): void
    {
        $this->people['staff']->update(['status' => EmployeeStatus::Suspended]);
        $this->accountOf($this->people['staff2'])->update(['is_active' => false]);
        $noLogin = Employee::factory()->create(['department_id' => $this->units['a1']->id]);

        $ids = $this->people()->assignable($this->people['headA'])->pluck('id')->all();

        $this->assertNotContains($this->people['staff']->id, $ids);
        $this->assertNotContains($this->people['staff2']->id, $ids);
        $this->assertNotContains($noLogin->id, $ids);
        $this->assertFalse($this->people()->canCollaborate($noLogin));
        $this->assertTrue($this->people()->canCollaborate($this->people['staffB']));
    }

    public function test_the_assigner_reviews_while_managing_the_assignee(): void
    {
        $task = $this->task($this->people['headA'], $this->people['staff']);

        $this->assertSame($this->people['headA']->id, $this->people()->reviewerOf($task)?->id);
    }

    public function test_review_passes_when_the_assigner_leaves_or_the_assignee_moves(): void
    {
        $task = $this->task($this->people['headA'], $this->people['staff']);
        $this->people['staff']->update(['department_id' => $this->units['b']->id]);
        $this->assertSame($this->people['headB']->id, $this->people()->reviewerOf($task->fresh())?->id);

        $other = $this->task($this->people['headA'], $this->people['staff2']);
        $this->people['headA']->update(['status' => EmployeeStatus::Terminated]);
        $this->assertSame($this->people['headA1']->id, $this->people()->reviewerOf($other->fresh())?->id);
    }

    public function test_who_sees_a_task(): void
    {
        $task = $this->task($this->people['headA1'], $this->people['staff'], ['collaborator_ids' => [$this->people['staffB']->id]]);

        foreach (['staff', 'headA1', 'staffB', 'headA', 'gm'] as $key) {
            $this->assertTrue($this->people()->visibleTo($this->accountOf($this->people[$key]))->whereKey($task->id)->exists(), $key);
        }

        foreach (['staff2', 'headB'] as $key) {
            $this->assertFalse($this->people()->visibleTo($this->accountOf($this->people[$key]))->whereKey($task->id)->exists(), $key);
        }
    }

    public function test_reviewers_of_a_page_cost_the_same_for_one_task_or_ten(): void
    {
        $one = collect([$this->task($this->people['headA1'], $this->people['staff'])]);
        $ten = collect(range(1, 10))->map(fn (int $i) => $this->task(
            $i % 2 === 0 ? $this->people['headA1'] : $this->people['headB'],
            $i % 2 === 0 ? $this->people['staff2'] : $this->people['staffB'],
        ));

        $count = function ($tasks): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->people()->reviewersOf($tasks);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->assertSame($count($one), $count($ten));
    }
}
