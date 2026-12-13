<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * Creating, reading, listing and deleting tasks (tasks design §4, §6, §13).
 */
class TaskCreateAndReadTest extends TestCase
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

    /**
     * @return array<int, int>
     */
    private function ids(string $query): array
    {
        return array_column($this->getJson('/api/tasks'.$query)->assertOk()->json('data'), 'id');
    }

    public function test_a_manager_assigns_a_task_with_files_and_collaborators(): void
    {
        Storage::fake('local');
        $this->actingAsPerson($this->people['headA1']);

        $response = $this->postJson('/api/tasks', [
            'title'            => 'إعداد تقرير الربع',
            'assignee_id'      => $this->people['staff']->id,
            'due_date'         => '2027-03-18',
            'collaborator_ids' => [$this->people['staffB']->id],
            'attachments'      => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
        ])->assertCreated()
            ->assertJsonPath('message', 'تم إسناد المهمة.')
            ->assertJsonPath('data.status.value', 1)
            ->assertJsonPath('data.status.label', 'جديدة')
            ->assertJsonPath('data.priority.value', 2)
            ->assertJsonPath('data.due_date', '2027-03-18')
            ->assertJsonPath('data.original_due_date', '2027-03-18')
            ->assertJsonPath('data.department.id', $this->units['a1']->id)
            ->assertJsonPath('data.assignee.id', $this->people['staff']->id)
            ->assertJsonPath('data.reviewer.id', $this->people['headA1']->id)
            ->assertJsonPath('data.collaborators.0.id', $this->people['staffB']->id)
            ->assertJsonPath('data.abilities.can_delete', true);

        $task = Task::findOrFail($response->json('data.id'));
        $this->assertCount(1, $task->attachments);
        $this->assertSame(['created'], $task->events->pluck('type.value')->all());
        $this->assertSame(['task.assigned'], $this->notificationsOf($this->people['staff']));
        $this->assertSame(['task.collaborator_added'], $this->notificationsOf($this->people['staffB']));
    }

    public function test_assigning_outside_the_subtree_or_to_oneself_is_refused(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $this->postJson('/api/tasks', ['title' => 'x', 'assignee_id' => $this->people['staffB']->id, 'due_date' => '2027-03-18'])
            ->assertForbidden()
            ->assertJsonPath('message', 'لا يمكنك إسناد مهمة إلى هذا الموظف.');
        $this->postJson('/api/tasks', ['title' => 'x', 'assignee_id' => $this->people['headA1']->id, 'due_date' => '2027-03-18'])
            ->assertForbidden();

        $this->assertSame(0, Task::count());
    }

    public function test_a_due_date_before_today_is_refused(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $this->postJson('/api/tasks', ['title' => 'x', 'assignee_id' => $this->people['staff']->id, 'due_date' => '2027-03-14'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['due_date' => 'لا يمكن أن يكون الموعد قبل اليوم.']);
        $this->postJson('/api/tasks', ['title' => 'x', 'assignee_id' => $this->people['staff']->id, 'due_date' => '2027-03-15'])
            ->assertCreated();
    }

    public function test_the_assignee_cannot_be_a_collaborator(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $this->postJson('/api/tasks', [
            'title' => 'x', 'assignee_id' => $this->people['staff']->id, 'due_date' => '2027-03-18',
            'collaborator_ids' => [$this->people['staff']->id],
        ])->assertUnprocessable()->assertJsonValidationErrors(['collaborator_ids' => 'المنفّذ والمُسند لا يُضافان متعاوناً.']);

        $this->assertSame(0, Task::count());
        $this->assertSame([], $this->notificationsOf($this->people['staff']));
    }

    public function test_assignable_lists_the_callers_subtree(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $ids = array_column($this->getJson('/api/tasks/assignable')->assertOk()->json('data'), 'id');

        $this->assertEqualsCanonicalizing([$this->people['staff']->id, $this->people['staff2']->id], $ids);
    }

    public function test_opening_it_as_the_assignee_marks_it_seen_once(): void
    {
        $task = $this->task($this->people['headA1'], $this->people['staff']);

        $this->actingAsPerson($this->people['headA1']);
        $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('data.seen_at', null);

        $this->actingAsPerson($this->people['staff']);
        $this->getJson("/api/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('data.abilities.can_start', true)
            ->assertJsonPath('data.abilities.can_review', false);
        $this->getJson("/api/tasks/{$task->id}")->assertOk();

        $this->assertNotNull($task->fresh()->seen_at);
        $this->assertSame(1, $task->events()->where('type', 'seen')->count());
    }

    public function test_an_outsider_cannot_open_it(): void
    {
        $task = $this->task($this->people['headA1'], $this->people['staff']);
        $this->actingAsPerson($this->people['staff2']);

        $this->getJson("/api/tasks/{$task->id}")->assertForbidden()
            ->assertJsonPath('message', 'لا يمكنك الاطلاع على هذه المهمة.');
    }

    public function test_the_views_and_filters(): void
    {
        $t1 = $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-16']);
        $t2 = $this->task($this->people['headA'], $this->people['staff2'], ['due_date' => '2027-03-17']);

        $this->actingAsPerson($this->people['staff']);
        $this->assertSame([$t1->id], $this->ids('?view=mine'));

        $this->actingAsPerson($this->people['headA1']);
        $this->assertSame([$t1->id], $this->ids('?view=assigned_by_me'));
        $this->assertSame([], $this->ids('?view=to_review'));

        $this->actingAsPerson($this->people['headA']);
        $this->assertSame([$t1->id, $t2->id], $this->ids('?view=unit'));
        $this->assertSame([$t2->id], $this->ids('?view=unit&due_from=2027-03-17'));
        $this->assertSame([$t1->id], $this->ids('?assignee_id='.$this->people['staff']->id));

        $t1->forceFill(['status' => TaskStatus::Submitted])->save();
        $this->actingAsPerson($this->people['headA1']);
        $this->assertSame([$t1->id], $this->ids('?view=to_review'));
        $this->assertSame([$t1->id], $this->ids('?status=3'));
    }

    public function test_an_overdue_row_says_so(): void
    {
        $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-16']);
        Carbon::setTestNow(Carbon::parse('2027-03-18 09:00:00', config('attendance.timezone')));
        $this->actingAsPerson($this->people['staff']);

        $this->getJson('/api/tasks?view=mine')->assertOk()
            ->assertJsonPath('data.0.timeliness', 'overdue')
            ->assertJsonPath('data.0.effective_due.date', '2027-03-16')
            ->assertJsonPath('data.0.effective_due.moved', false);
    }

    public function test_the_assigner_deletes_only_before_it_is_seen(): void
    {
        $unseen = $this->task($this->people['headA1'], $this->people['staff']);
        $seen = $this->task($this->people['headA1'], $this->people['staff']);
        $seen->forceFill(['seen_at' => now()])->save();
        $before = $this->notificationsOf($this->people['staff']);

        $this->actingAsPerson($this->people['headA']);
        $this->deleteJson("/api/tasks/{$unseen->id}")->assertForbidden();

        $this->actingAsPerson($this->people['headA1']);
        $this->deleteJson("/api/tasks/{$unseen->id}")->assertOk()->assertJsonPath('message', 'تم حذف المهمة.');
        $this->deleteJson("/api/tasks/{$seen->id}")->assertUnprocessable()
            ->assertJsonPath('message', 'اطّلع المنفّذ على المهمة؛ لا تُحذف بل تُلغى بسبب.');

        $this->assertSoftDeleted($unseen);
        $this->assertSame($before, $this->notificationsOf($this->people['staff']), 'deleting tells nobody');
    }

    public function test_a_task_the_assignee_acted_on_is_seen_and_not_deleted(): void
    {
        foreach (['start', 'submissions'] as $act) {
            $task = $this->task($this->people['headA1'], $this->people['staff']);
            $this->actingAsPerson($this->people['staff']);
            $this->postJson("/api/tasks/{$task->id}/{$act}", [])->assertOk();

            $this->assertNotNull($task->fresh()->seen_at, $act);
            $this->actingAsPerson($this->people['headA1']);
            $this->deleteJson("/api/tasks/{$task->id}")->assertUnprocessable()
                ->assertJsonPath('message', 'اطّلع المنفّذ على المهمة؛ لا تُحذف بل تُلغى بسبب.');
        }

        $task = $this->task($this->people['headA1'], $this->people['staff']);
        $this->actingAsPerson($this->people['staff']);
        $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => '2027-03-25', 'reason' => 'x'])->assertOk();
        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'x'])->assertCreated();
        $this->assertNotNull($task->fresh()->seen_at);
        $this->assertSame(1, $task->events()->where('type', 'seen')->count());
    }
}
