<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Models\Notification;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskExtension;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * The work: start, submit, accept, return (tasks design §6, T8, T12).
 */
class TaskWorkTest extends TestCase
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

    private function submit(Task $task, array $body = ['note' => 'تم']): int
    {
        $this->actingAsPerson($this->people['staff']);

        return (int) $this->postJson("/api/tasks/{$task->id}/submissions", $body)->assertOk()->json('data.submissions.0.id');
    }

    private function on(string $date): void
    {
        Carbon::setTestNow(Carbon::parse($date.' 10:00:00', config('attendance.timezone')));
    }

    public function test_the_assignee_starts_then_submits_and_the_reviewer_is_told(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['staff']);

        $this->postJson("/api/tasks/{$task->id}/start")->assertOk()
            ->assertJsonPath('message', 'بدأ العمل على المهمة.')->assertJsonPath('data.status.value', 2);
        $this->postJson("/api/tasks/{$task->id}/submissions", ['note' => 'أنجزت'])->assertOk()
            ->assertJsonPath('message', 'تم رفع المهمة للمراجعة.')
            ->assertJsonPath('data.status.value', 3)
            ->assertJsonPath('data.submissions.0.submitted_on', '2027-03-15')
            ->assertJsonPath('data.submissions.0.note', 'أنجزت')
            ->assertJsonPath('data.submissions.0.outcome', null);

        $this->assertNotNull($task->fresh()->started_at);
        $this->assertSame(['task.submitted'], $this->notificationsOf($this->people['headA1']));
    }

    public function test_submitting_from_new_passes_through_in_progress(): void
    {
        $task = $this->aTask();
        $this->submit($task);

        $this->assertSame(['created', 'seen', 'started', 'submitted'], $task->events()->pluck('type')->map->value->all());
    }

    public function test_a_required_file_is_enforced(): void
    {
        Storage::fake('local');
        $task = $this->aTask(['requires_attachment' => true]);
        $this->actingAsPerson($this->people['staff']);

        $this->postJson("/api/tasks/{$task->id}/submissions", ['note' => 'تم'])->assertUnprocessable()
            ->assertJsonValidationErrors(['attachments' => 'هذه المهمة تتطلب إرفاق ملف عند الرفع.']);
        $this->assertSame(0, $task->submissions()->count());

        $this->postJson("/api/tasks/{$task->id}/submissions", ['attachments' => [UploadedFile::fake()->create('r.pdf', 5, 'application/pdf')]])
            ->assertOk()->assertJsonCount(1, 'data.submissions.0.attachments');
    }

    public function test_a_slow_review_keeps_the_task_on_time(): void
    {
        $task = $this->aTask(['due_date' => '2027-03-16']);
        $this->on('2027-03-16');
        $submission = $this->submit($task);

        $this->on('2027-03-23');
        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertOk()
            ->assertJsonPath('message', 'تم اعتماد المهمة.')
            ->assertJsonPath('data.status.value', 4)
            ->assertJsonPath('data.done_on', '2027-03-16')
            ->assertJsonPath('data.timeliness', 'on_time')
            ->assertJsonPath('data.submissions.0.outcome.value', 1);

        $this->assertSame(['task.assigned', 'task.accepted'], $this->notificationsOf($this->people['staff']));
    }

    public function test_returning_counts_and_reopens(): void
    {
        $task = $this->aTask();
        $submission = $this->submit($task);

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/return", [])->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => 'اكتب السبب.']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/return", ['reason' => 'ينقصه الملخص'])->assertOk()
            ->assertJsonPath('message', 'تمت إعادة المهمة.')
            ->assertJsonPath('data.status.value', 2)
            ->assertJsonPath('data.returns_count', 1)
            ->assertJsonPath('data.submissions.0.return_reason', 'ينقصه الملخص');

        $notice = Notification::where('user_id', $this->accountOf($this->people['staff'])->id)->where('type', 'task.returned')->sole();
        $this->assertStringContainsString('ينقصه الملخص', (string) $notice->body);

        $this->submit($task);
        $this->assertSame(2, $task->submissions()->count());
    }

    public function test_review_passes_to_the_current_manager_when_the_assigner_moved(): void
    {
        $task = $this->aTask();
        $this->people['staff']->update(['department_id' => $this->units['b']->id]);
        $submission = $this->submit($task);

        $this->assertSame(['task.submitted'], $this->notificationsOf($this->people['headB']));
        $this->assertSame([], $this->notificationsOf($this->people['headA1']));

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertForbidden();

        $this->actingAsPerson($this->people['headB']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertOk();
        $this->assertSame($this->units['a1']->id, $task->fresh()->department_id);
    }

    public function test_the_passed_reviewer_opens_lists_and_downloads_what_they_review(): void
    {
        Storage::fake('local');
        $task = $this->aTask();
        $this->people['staff']->update(['department_id' => $this->units['b']->id]);
        $this->actingAsPerson($this->people['staff']);
        $this->postJson("/api/tasks/{$task->id}/submissions", ['attachments' => [UploadedFile::fake()->create('w.pdf', 5, 'application/pdf')]])->assertOk();
        $file = $task->submissions()->sole()->attachments()->sole();

        $this->actingAsPerson($this->people['headB']);
        $this->getJson("/api/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('data.reviewer.id', $this->people['headB']->id)
            ->assertJsonPath('data.abilities.can_review', true);
        $this->getJson("/api/tasks/{$task->id}/comments")->assertOk();
        $this->get("/api/tasks/{$task->id}/attachments/{$file->id}")->assertOk();
        $this->getJson('/api/tasks?view=to_review')->assertOk()->assertJsonPath('data.0.id', $task->id);

        $this->actingAsPerson($this->people['staffB']);
        $this->getJson("/api/tasks/{$task->id}")->assertForbidden();
    }

    public function test_a_second_submit_or_accept_is_refused(): void
    {
        $task = $this->aTask();
        $submission = $this->submit($task);

        $this->postJson("/api/tasks/{$task->id}/submissions", ['note' => 'مرة ثانية'])->assertUnprocessable()
            ->assertJsonPath('message', 'لا يمكن رفع المهمة في حالتها الحالية.');

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertOk();
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertUnprocessable()
            ->assertJsonPath('message', 'تم البت في هذا الرفع من قبل.');
    }

    public function test_accepting_waits_for_a_pending_extension(): void
    {
        $task = $this->aTask();
        $submission = $this->submit($task);
        TaskExtension::create([
            'task_id' => $task->id, 'requested_by' => $this->people['staff']->id, 'from_due_date' => '2027-03-18',
            'requested_due_date' => '2027-03-25', 'reason' => 'ضغط عمل',
        ]);

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertUnprocessable()
            ->assertJsonPath('message', 'قرّر طلب التمديد المعلّق أولاً.');
    }

    public function test_only_the_assignee_works_and_only_the_reviewer_decides(): void
    {
        $task = $this->aTask();

        $this->actingAsPerson($this->people['headA1']);
        $this->postJson("/api/tasks/{$task->id}/start")->assertForbidden();

        $submission = $this->submit($task);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertForbidden();

        $this->actingAsPerson($this->people['headA']);
        $this->postJson("/api/tasks/{$task->id}/submissions/{$submission}/accept")->assertForbidden();
    }
}
