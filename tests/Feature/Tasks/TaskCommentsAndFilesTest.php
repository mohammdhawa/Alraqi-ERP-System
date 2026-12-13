<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Models\Task;
use App\Shared\Models\Attachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * A task's thread and its files (tasks design §5.5, §5.8, §13; plan D4, D9).
 */
class TaskCommentsAndFilesTest extends TestCase
{
    use RefreshDatabase;
    use TaskFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTasks();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownTasks();
        parent::tearDown();
    }

    private function aTask(): Task
    {
        return $this->task($this->people['headA1'], $this->people['staff'], ['collaborator_ids' => [$this->people['staffB']->id]]);
    }

    private function pdf(string $name = 'f.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 5, 'application/pdf');
    }

    public function test_parties_comment_with_files_and_the_others_are_told(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['staffB']);

        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'أرفقت المسودة', 'attachments' => [$this->pdf()]])
            ->assertCreated()->assertJsonPath('message', 'تمت إضافة التعليق.')
            ->assertJsonPath('data.author.id', $this->people['staffB']->id)
            ->assertJsonPath('data.body', 'أرفقت المسودة')
            ->assertJsonCount(1, 'data.attachments');

        $this->assertContains('task.commented', $this->notificationsOf($this->people['headA1']));
        $this->assertContains('task.commented', $this->notificationsOf($this->people['staff']));
        $this->assertNotContains('task.commented', $this->notificationsOf($this->people['staffB']));

        $this->getJson("/api/tasks/{$task->id}/comments")->assertOk()->assertJsonPath('data.0.body', 'أرفقت المسودة');
    }

    public function test_a_manager_above_reads_but_does_not_comment(): void
    {
        $task = $this->aTask();
        $this->actingAsPerson($this->people['headA']);

        $this->getJson("/api/tasks/{$task->id}/comments")->assertOk();
        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'ملاحظة'])->assertForbidden();
    }

    public function test_the_passed_reviewer_comments(): void
    {
        $task = $this->aTask();
        $this->people['staff']->update(['department_id' => $this->units['b']->id]);

        $this->actingAsPerson($this->people['staff']);
        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'سؤال'])->assertCreated();
        $this->assertContains('task.commented', $this->notificationsOf($this->people['headB']));

        $this->actingAsPerson($this->people['headB']);
        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'جواب'])->assertCreated();
    }

    public function test_a_locked_task_takes_no_comment(): void
    {
        $task = $this->aTask();
        $task->forceFill(['locked_at' => now()])->save();
        $this->actingAsPerson($this->people['staff']);

        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'x'])->assertUnprocessable()
            ->assertJsonPath('message', 'هذه المهمة مقفلة بعد اعتماد تقييم فترتها.');
        $this->postJson("/api/tasks/{$task->id}/comments", [])->assertUnprocessable();
    }

    public function test_files_download_for_viewers_only(): void
    {
        $this->actingAsPerson($this->people['headA1']);
        $taskId = $this->postJson('/api/tasks', [
            'title' => 'x', 'assignee_id' => $this->people['staff']->id, 'due_date' => '2027-03-18', 'attachments' => [$this->pdf('task.pdf')],
        ])->assertCreated()->json('data.id');
        $task = Task::findOrFail($taskId);

        $this->actingAsPerson($this->people['staff']);
        $this->postJson("/api/tasks/{$task->id}/submissions", ['attachments' => [$this->pdf('work.pdf')]])->assertOk();
        $this->postJson("/api/tasks/{$task->id}/comments", ['body' => 'x', 'attachments' => [$this->pdf('note.pdf')]])->assertCreated();

        $files = Attachment::query()->orderBy('id')->get();
        $this->assertCount(3, $files);

        $this->actingAsPerson($this->people['headA']);
        foreach ($files as $file) {
            $this->get("/api/tasks/{$task->id}/attachments/{$file->id}")->assertOk();
        }

        $this->actingAsPerson($this->people['staff2']);
        $this->getJson("/api/tasks/{$task->id}/attachments/{$files[0]->id}")->assertForbidden();

        $other = $this->task($this->people['headA1'], $this->people['staff']);
        $this->actingAsPerson($this->people['headA1']);
        $this->getJson("/api/tasks/{$other->id}/attachments/{$files[0]->id}")->assertNotFound();
    }
}
