<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskComment;
use App\Shared\Services\AttachmentStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A task's thread (tasks design §5.5): its parties comment, with files —
 * the assigner, the assignee, the collaborators, and the reviewer when review
 * has passed to someone else (plan D4). Managers above read it but do not
 * write (Q3). Open on done and cancelled tasks until the task is locked (D9).
 */
final class TaskComments
{
    public function __construct(
        private readonly TaskAbilities $abilities,
        private readonly TaskPeople $people,
        private readonly AttachmentStore $files,
        private readonly TaskNotifier $notifier,
    ) {}

    /**
     * @param  array<int, UploadedFile>  $files
     */
    public function post(Task $task, User $by, string $body, array $files = []): TaskComment
    {
        $me = $this->abilities->employeeOf($by);
        $reviewer = $this->people->reviewerOf($task);

        if (! $this->abilities->isParty($task, $me, $reviewer)) {
            throw TaskException::forbidden();
        }

        // A lock fixes the task's result, not the talk on it (plan Q13).
        $stored = [];

        try {
            $comment = DB::transaction(function () use ($task, $by, $me, $body, $files, &$stored): TaskComment {
                $comment = $task->comments()->create(['author_id' => $me->getKey(), 'body' => $body]);

                if ((int) $task->assignee_id === (int) $me->getKey()) {
                    $task->markSeen($by);
                }

                foreach ($files as $file) {
                    $stored[] = $this->files->store($file, $comment, $by)->path;
                }

                return $comment;
            });
        } catch (Throwable $e) {
            $this->files->deleteFiles($stored);

            throw $e;
        }

        $parties = [
            $task->assigned_by,
            $task->assignee_id,
            $reviewer?->getKey(),
            ...$task->collaborators()->pluck('employee_id')->all(),
        ];

        $this->notifier->commented($task, array_values(array_diff(
            array_map('intval', array_filter($parties)),
            [(int) $me->getKey()],
        )), $body);

        return $comment;
    }
}
