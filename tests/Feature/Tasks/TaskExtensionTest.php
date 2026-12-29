<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * Extensions (tasks design §6, T10): the assignee asks, the reviewer decides;
 * only an approved one moves the due date.
 */
class TaskExtensionTest extends TestCase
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

    private function aTask(): Task
    {
        return $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-16']);
    }

    private function request(Task $task, string $date = '2027-03-25'): int
    {
        $this->actingAsPerson($this->people['staff']);

        return (int) $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => $date, 'reason' => 'ضغط عمل'])
            ->assertOk()->json('data.extensions.0.id');
    }

    public function test_the_assignee_requests_and_the_reviewer_is_told(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['staff']);

        $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => '2027-03-25', 'reason' => 'ضغط عمل'])
            ->assertOk()->assertJsonPath('message', 'تم إرسال طلب التمديد.')
            ->assertJsonPath('data.extensions.0.status.value', 1)
            ->assertJsonPath('data.extensions.0.from_due_date', '2027-03-16')
            ->assertJsonPath('data.has_pending_extension', true)
            ->assertJsonPath('data.abilities.can_request_extension', false);

        $this->assertSame(['task.extension_requested'], $this->notificationsOf($this->people['headA1']));
    }

    public function test_approval_moves_the_due_date_and_keeps_the_original(): void
    {
        $task = $this->aTask();
        $extension = $this->request($task);

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/extensions/{$extension}/approve", ['note' => 'موافق'])
            ->assertOk()->assertJsonPath('message', 'تمت الموافقة على التمديد.')
            ->assertJsonPath('data.due_date', '2027-03-25')
            ->assertJsonPath('data.original_due_date', '2027-03-16')
            ->assertJsonPath('data.extensions.0.status.value', 2)
            ->assertJsonPath('data.extensions.0.decision_note', 'موافق');

        $this->assertSame(['task.assigned', 'task.extension_decided'], $this->notificationsOf($this->people['staff']));
    }

    public function test_rejection_keeps_the_date(): void
    {
        $task = $this->aTask();
        $extension = $this->request($task);

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/extensions/{$extension}/reject", ['note' => 'الموعد ثابت'])
            ->assertOk()->assertJsonPath('message', 'تم رفض التمديد.')
            ->assertJsonPath('data.due_date', '2027-03-16')
            ->assertJsonPath('data.extensions.0.status.value', 3);

        $this->postJson("/api/tasks/{$task->id}/extensions/{$extension}/approve")->assertUnprocessable()
            ->assertJsonPath('message', 'تم البت في طلب التمديد من قبل.');
    }

    public function test_one_pending_at_a_time_and_only_while_open(): void
    {
        $task = $this->aTask();
        $this->request($task);

        $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => '2027-03-26', 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonPath('message', 'يوجد طلب تمديد بانتظار القرار.');

        $other = $this->aTask();
        $this->postJson("/api/tasks/{$other->id}/submissions", ['note' => 'تم'])->assertOk();
        $this->postJson("/api/tasks/{$other->id}/extensions", ['requested_due_date' => '2027-03-26', 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonPath('message', 'لا يُطلب التمديد إلا لمهمة جديدة أو قيد التنفيذ.');
    }

    public function test_the_new_date_must_be_later(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['staff']);

        $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => '2027-03-16', 'reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['requested_due_date' => 'الموعد المطلوب يجب أن يكون بعد الموعد الحالي.']);
        $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => '2027-03-25'])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    }

    public function test_only_the_reviewer_decides(): void
    {
        $task = $this->aTask();
        $extension = $this->request($task);

        $this->postJson("/api/tasks/{$task->id}/extensions/{$extension}/approve")->assertForbidden();

        $this->actingAsPerson($this->people['headA']);
        $this->postJson("/api/tasks/{$task->id}/extensions/{$extension}/approve")->assertForbidden();

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/extensions", ['requested_due_date' => '2027-03-26', 'reason' => 'x'])->assertForbidden();
    }
}
