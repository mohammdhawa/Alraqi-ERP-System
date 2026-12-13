<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Models\Notification;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskExtension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * Editing, collaborators and cancelling (tasks design §4, §6, T17).
 */
class TaskEditCancelTest extends TestCase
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

    private function aTask(array $input = []): Task
    {
        return $this->task($this->people['headA1'], $this->people['staff'], $input);
    }

    public function test_the_assigner_edits_and_the_change_is_logged(): void
    {
        $task = $this->aTask(['title' => 'قديم']);
        $this->actingAsPerson($this->people['headA1']);

        $this->patchJson("/api/tasks/{$task->id}", ['title' => 'جديد', 'priority' => 4, 'description' => null])
            ->assertOk()->assertJsonPath('message', 'تم تعديل المهمة.')
            ->assertJsonPath('data.title', 'جديد')->assertJsonPath('data.priority.value', 4);

        $event = $task->events()->where('type', 'edited')->sole();
        $this->assertSame(['changes' => ['title' => ['قديم', 'جديد'], 'priority' => [2, 4]]], $event->data);
    }

    public function test_the_due_date_moves_only_by_an_extension(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['headA1']);

        $this->patchJson("/api/tasks/{$task->id}", ['due_date' => '2027-03-25'])
            ->assertUnprocessable()->assertJsonValidationErrors(['due_date' => 'يتغير الموعد بطلب تمديد فقط.']);
        $this->assertSame('2027-03-18', $task->fresh()->due_date->toDateString());
    }

    public function test_a_done_or_cancelled_or_locked_task_is_not_edited(): void
    {
        $done = $this->aTask();
        $done->forceFill(['status' => TaskStatus::Done])->save();
        $locked = $this->aTask();
        $locked->forceFill(['locked_at' => now()])->save();
        $this->actingAsPerson($this->people['headA1']);

        $this->patchJson("/api/tasks/{$done->id}", ['title' => 'x'])->assertUnprocessable()
            ->assertJsonPath('message', 'لا تُعدَّل مهمة منجزة أو ملغاة.');
        $this->patchJson("/api/tasks/{$locked->id}", ['title' => 'x'])->assertUnprocessable()
            ->assertJsonPath('message', 'هذه المهمة مقفلة بعد اعتماد تقييم فترتها.');
    }

    public function test_the_assignee_cannot_edit(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['staff']);

        $this->patchJson("/api/tasks/{$task->id}", ['title' => 'x'])->assertForbidden();
    }

    public function test_collaborators_are_added_and_removed(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['headA1']);

        $this->postJson("/api/tasks/{$task->id}/collaborators", ['employee_ids' => [$this->people['staffB']->id]])
            ->assertOk()->assertJsonPath('message', 'تم تحديث المتعاونين.')
            ->assertJsonPath('data.collaborators.0.id', $this->people['staffB']->id);
        $this->postJson("/api/tasks/{$task->id}/collaborators", ['employee_ids' => [$this->people['staffB']->id]])->assertOk();
        $this->assertSame(['task.collaborator_added'], $this->notificationsOf($this->people['staffB']));
        $this->assertSame(1, $task->collaborators()->count());

        $this->postJson("/api/tasks/{$task->id}/collaborators", ['employee_ids' => [$this->people['staff']->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['employee_ids' => 'المنفّذ والمُسند لا يُضافان متعاوناً.']);

        $this->deleteJson("/api/tasks/{$task->id}/collaborators/{$this->people['staffB']->id}")->assertOk()
            ->assertJsonPath('data.collaborators', []);
        $this->assertSame(1, $task->events()->where('type', 'collaborator_removed')->count());

        $this->actingAsPerson($this->people['staff']);
        $this->postJson("/api/tasks/{$task->id}/collaborators", ['employee_ids' => [$this->people['staff2']->id]])->assertForbidden();
    }

    public function test_only_the_assigner_or_the_general_manager_cancels(): void
    {
        $task = $this->aTask(['collaborator_ids' => [$this->people['staffB']->id]]);

        $this->actingAsPerson($this->people['headA']);
        $this->postJson("/api/tasks/{$task->id}/cancel", ['reason' => 'لم تعد مطلوبة'])->assertForbidden();

        $gm = $this->actingAsPerson($this->people['gm']);
        $this->postJson("/api/tasks/{$task->id}/cancel", ['reason' => 'لم تعد مطلوبة'])
            ->assertOk()->assertJsonPath('message', 'تم إلغاء المهمة.')
            ->assertJsonPath('data.status.value', 5)
            ->assertJsonPath('data.cancellation_reason', 'لم تعد مطلوبة');

        $this->assertSame($gm->id, $task->fresh()->cancelled_by);
        foreach (['staff', 'staffB'] as $key) {
            $notice = Notification::where('user_id', $this->accountOf($this->people[$key])->id)->where('type', 'task.cancelled')->sole();
            $this->assertStringContainsString('لم تعد مطلوبة', (string) $notice->body);
        }
    }

    public function test_cancelling_withdraws_a_pending_extension(): void
    {
        $task = $this->aTask();
        $extension = TaskExtension::create([
            'task_id' => $task->id, 'requested_by' => $this->people['staff']->id, 'from_due_date' => '2027-03-18',
            'requested_due_date' => '2027-03-25', 'reason' => 'ضغط عمل',
        ]);
        $this->actingAsPerson($this->people['headA1']);

        $this->postJson("/api/tasks/{$task->id}/cancel", ['reason' => 'أُلغي المشروع'])->assertOk();

        $this->assertSame(ExtensionStatus::Withdrawn, $extension->fresh()->status);
    }

    public function test_a_done_task_cannot_be_cancelled_and_a_reason_is_required(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['headA1']);

        $this->postJson("/api/tasks/{$task->id}/cancel", [])->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'اكتب السبب.']);

        $task->forceFill(['status' => TaskStatus::Done])->save();
        $this->postJson("/api/tasks/{$task->id}/cancel", ['reason' => 'x'])->assertUnprocessable()
            ->assertJsonPath('message', 'لا يمكن إلغاء المهمة في حالتها الحالية.');
    }
}
