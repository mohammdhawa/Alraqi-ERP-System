<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskComment;
use App\Modules\Tasks\Models\TaskSubmission;
use App\Modules\Tasks\Services\TaskPresenter;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /api/tasks/{task}/attachments/{attachment} — a file of the task, of one
 * of its submissions or of one of its comments, or of the series it is an
 * occurrence of (Q9), to anyone who sees the task.
 * Any other file is not this task's: 404.
 */
class TaskAttachmentController extends Controller
{
    public function __invoke(Request $request, Task $task, Attachment $attachment, TaskPresenter $presenter, AttachmentStore $store): StreamedResponse
    {
        $presenter->assertVisible($task, $request->user());

        $belongs = match ($attachment->attachable_type) {
            'task'            => (int) $attachment->attachable_id === (int) $task->id,
            'task_submission' => TaskSubmission::query()->whereKey($attachment->attachable_id)->where('task_id', $task->id)->exists(),
            'task_comment'    => TaskComment::query()->whereKey($attachment->attachable_id)->where('task_id', $task->id)->exists(),
            'task_series'     => $task->series_id !== null && (int) $attachment->attachable_id === (int) $task->series_id,
            default           => false,
        };

        abort_unless($belongs, 404);

        return $store->stream($attachment);
    }
}
