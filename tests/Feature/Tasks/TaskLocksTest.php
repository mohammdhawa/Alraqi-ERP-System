<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskExtension;
use App\Modules\Tasks\Services\TaskLocks;
use App\Modules\Tasks\Services\TaskPerformance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * The lock (tasks design §9.3; plan F5–F7, Q13): the evaluation approves a
 * period and its counted tasks keep their result. The work on an open one
 * goes on; cancelling, deleting and extending it do not. Today is Monday
 * 2027-03-15; OFFICE works Saturday to Thursday.
 */
class TaskLocksTest extends TestCase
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

    private function lock(Employee $employee, string $to): int
    {
        return app(TaskLocks::class)->lockThrough($employee->id, $to);
    }

    /** @param  array<string, mixed>  $state */
    private function due(string $date, array $state = [], ?Employee $assignee = null): Task
    {
        return $this->dueTask($this->people['headA1'], $assignee ?? $this->people['staff'], $date, $state);
    }

    /** @return array<string, mixed> */
    private function done(string $on): array
    {
        return ['status' => TaskStatus::Done, 'done_on' => $on, 'done_at' => $on.' 10:00:00'];
    }

    private function pendingExtension(Task $task): TaskExtension
    {
        return $task->extensions()->forceCreate([
            'requested_by'       => $task->assignee_id,
            'from_due_date'      => $task->due_date->toDateString(),
            'requested_due_date' => '2027-03-25',
            'reason'             => 'ضغط عمل',
            'status'             => ExtensionStatus::Pending,
        ]);
    }

    public function test_lock_through_locks_the_counted_tasks_up_to_the_date(): void
    {
        $done = $this->due('2027-03-04', $this->done('2027-03-04'));
        $open = $this->due('2027-03-03');
        $friday = $this->due('2027-03-12');
        $cancelled = $this->due('2027-03-01', ['status' => TaskStatus::Cancelled, 'cancelled_at' => '2027-03-02 10:00:00']);
        $other = $this->due('2027-03-01', [], $this->people['staff2']);

        $this->assertSame(2, $this->lock($this->people['staff'], '2027-03-12'));

        $this->assertSame(['2027-03-04', '2027-03-03'], [$done->refresh()->locked_due?->toDateString(), $open->refresh()->locked_due?->toDateString()]);
        $this->assertNotNull($done->locked_at);
        $this->assertNotNull($open->locked_at);

        foreach ([$friday, $cancelled, $other] as $untouched) {
            $this->assertNull($untouched->refresh()->locked_at);
        }

        foreach ([$done, $open] as $locked) {
            $events = $locked->events()->where('type', TaskEventType::Locked->value)->get();
            $this->assertCount(1, $events);
            $this->assertNull($events[0]->actor_id);
            $this->assertSame(['through' => '2027-03-12'], $events[0]->data);
        }
    }

    public function test_locking_twice_locks_nothing_more(): void
    {
        $task = $this->due('2027-03-03');
        $this->lock($this->people['staff'], '2027-03-12');
        $at = $task->refresh()->locked_at?->toIso8601String();

        $this->travel(1)->hours();

        $this->assertSame(0, $this->lock($this->people['staff'], '2027-03-12'));
        $this->assertSame($at, $task->refresh()->locked_at?->toIso8601String());
    }

    public function test_a_task_not_yet_due_is_left_unlocked(): void
    {
        $open = $this->due('2027-03-20');
        $done = $this->due('2027-03-20', $this->done('2027-03-15'));

        $this->lock($this->people['staff'], '2027-03-31');

        $this->assertNull($open->refresh()->locked_at);
        $this->assertNotNull($done->refresh()->locked_at);
    }

    public function test_locking_withdraws_a_pending_extension(): void
    {
        $task = $this->due('2027-03-03', ['status' => TaskStatus::InProgress]);
        $extension = $this->pendingExtension($task);

        $this->lock($this->people['staff'], '2027-03-12');

        $this->assertSame(ExtensionStatus::Withdrawn, $extension->refresh()->status);
        $this->assertSame(
            ['through' => '2027-03-12', 'withdrawn_extension_id' => $extension->id],
            $task->events()->where('type', TaskEventType::Locked->value)->sole()->data,
        );

        $this->actingAsPerson($this->people['staff']);
        $submission = (int) $this->postJson("/api/tasks/{$task->id}/submissions", ['note' => 'أنجزت'])->assertOk()->json('data.submissions.0.id');
        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertOk();
    }

    public function test_a_locked_task_is_still_worked_reviewed_edited_and_commented(): void
    {
        $task = $this->due('2027-03-04');
        $this->lock($this->people['staff'], '2027-03-12');
        $this->travel(1)->hours();

        $this->actingAsPerson($this->people['staff']);
        $this->postJson("/api/tasks/{$task->id}/start")->assertOk();
        $submission = (int) $this->postJson("/api/tasks/{$task->id}/submissions", ['note' => 'أنجزت'])->assertOk()->json('data.submissions.0.id');
        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'تم'])->assertSuccessful();

        $this->actingAsPerson($this->people['headA1']);
        $this->patchJson("/api/tasks/{$task->id}", ['title' => 'عنوان جديد'])->assertOk();
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertOk();

        $this->assertSame(TaskStatus::Done, $task->refresh()->status);
        $row = app(TaskPerformance::class)->summarise([$this->people['staff']->id], '2027-03-01', '2027-03-12')[$this->people['staff']->id];
        $this->assertSame([1, 0, 0, 1], [$row['counted'], $row['on_time'], $row['late'], $row['not_done']]);
    }

    public function test_a_locked_task_is_neither_cancelled_deleted_nor_extended(): void
    {
        $task = $this->due('2027-03-04');
        $this->lock($this->people['staff'], '2027-03-12');

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/cancel", ['reason' => 'لم تعد لازمة'])->assertUnprocessable()
            ->assertJsonPath('message', TaskException::LOCKED);
        $this->deleteJson("/api/tasks/{$task->id}")->assertUnprocessable()
            ->assertJsonPath('message', TaskException::LOCKED);

        $this->actingAsPerson($this->people['staff']);
        $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => '2027-03-25', 'reason' => 'ضغط عمل'])
            ->assertUnprocessable()->assertJsonPath('message', TaskException::LOCKED);

        $extension = $this->pendingExtension($task);
        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/extensions/{$extension->id}/approve")->assertUnprocessable()
            ->assertJsonPath('message', TaskException::LOCKED);

        $this->assertSame('اعتُمد تقييم فترة هذه المهمة: لا تُلغى ولا تُحذف ولا يُمدَّد موعدها.', TaskException::LOCKED);
    }

    /**
     * Review finding I1: a task the lock left out because its date was past
     * `to` (a holiday moved it) must not move back into the approved period
     * when the holiday goes — it counts in the next open one.
     */
    public function test_a_task_moving_back_into_an_approved_period_counts_in_the_next_one(): void
    {
        $holiday = OfficialHoliday::create(['name' => 'عطلة', 'starts_on' => '2027-03-04', 'ends_on' => '2027-03-04']);
        $task = $this->due('2027-03-04');

        $this->assertSame(0, $this->lock($this->people['staff'], '2027-03-05'));
        $holiday->delete();

        $performance = app(TaskPerformance::class);
        $id = $this->people['staff']->id;
        $this->assertSame(0, $performance->summarise([$id], '2027-03-01', '2027-03-05')[$id]['counted']);
        $this->assertSame([1, 1], array_values(array_intersect_key(
            $performance->summarise([$id], '2027-03-06', '2027-03-12')[$id],
            array_flip(['counted', 'not_done']),
        )));

        $this->assertSame(1, $this->lock($this->people['staff'], '2027-03-12'));
        $this->assertSame('2027-03-06', $task->refresh()->locked_due?->toDateString());
    }

    /**
     * Review finding M1 (re-graded): an accept that waited on the lock's row
     * lock may stamp `done_at` in the lock's own second. The result is the one
     * stored at the lock, never re-derived from the two timestamps.
     */
    public function test_an_accept_in_the_locks_own_second_leaves_the_result_as_locked(): void
    {
        $task = $this->due('2027-03-04', ['status' => TaskStatus::InProgress]);
        $this->actingAsPerson($this->people['staff']);
        $submission = (int) $this->postJson("/api/tasks/{$task->id}/submissions", ['note' => 'أنجزت'])->assertOk()->json('data.submissions.0.id');

        $this->lock($this->people['staff'], '2027-03-12');
        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertOk();

        $this->assertSame($task->refresh()->locked_at?->toIso8601String(), $task->done_at?->toIso8601String());
        $row = app(TaskPerformance::class)->summarise([$this->people['staff']->id], '2027-03-01', '2027-03-12')[$this->people['staff']->id];
        $this->assertSame([1, 0, 1], [$row['counted'], $row['late'], $row['not_done']]);
    }

    public function test_a_locked_tasks_abilities_follow_the_lock(): void
    {
        $task = $this->due('2027-03-04', ['status' => TaskStatus::InProgress]);
        $this->lock($this->people['staff'], '2027-03-12');

        $this->actingAsPerson($this->people['headA1']);
        $this->getJson("/api/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('data.abilities.can_edit', true)
            ->assertJsonPath('data.abilities.can_manage_collaborators', true)
            ->assertJsonPath('data.abilities.can_cancel', false)
            ->assertJsonPath('data.abilities.can_delete', false);

        $this->actingAsPerson($this->people['staff']);
        $this->getJson("/api/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('data.abilities.can_submit', true)
            ->assertJsonPath('data.abilities.can_request_extension', false)
            ->assertJsonPath('data.abilities.can_comment', true);
    }
}
