<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Tasks\Enums\SubmissionOutcome;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSubmission;
use App\Shared\Services\AttachmentStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The work on a task (tasks design §6): the assignee starts and submits; the
 * reviewer (§4) accepts — the task is done on the submission's date, not the
 * review's (T8) — or returns it with a reason (T12). Each act locks the task
 * row and re-reads its state, so a double tap does nothing twice.
 */
final class TaskWork
{
    public const CANNOT_START = 'لا يمكن بدء المهمة في حالتها الحالية.';

    public const CANNOT_SUBMIT = 'لا يمكن رفع المهمة في حالتها الحالية.';

    public const FILE_REQUIRED = 'هذه المهمة تتطلب إرفاق ملف عند الرفع.';

    public const ALREADY_DECIDED = 'تم البت في هذا الرفع من قبل.';

    public const EXTENSION_FIRST = 'قرّر طلب التمديد المعلّق أولاً.';

    public function __construct(
        private readonly TaskAbilities $abilities,
        private readonly TaskPeople $people,
        private readonly TaskNotifier $notifier,
        private readonly AttendanceCalendar $calendar,
        private readonly AttachmentStore $files,
    ) {}

    public function start(Task $task, User $by): Task
    {
        $this->assertAssignee($task, $by);

        return DB::transaction(function () use ($task, $by): Task {
            $task = $this->locked($task);

            if ($task->status !== TaskStatus::New) {
                throw new TaskException(self::CANNOT_START);
            }

            $task->markSeen($by);

            $task->update(['status' => TaskStatus::InProgress, 'started_at' => now()]);
            $task->record(TaskEventType::Started, $by);

            return $task;
        });
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    public function submit(Task $task, User $by, ?string $note, array $files = []): TaskSubmission
    {
        $this->assertAssignee($task, $by);
        $stored = [];

        try {
            [$task, $submission] = DB::transaction(function () use ($task, $by, $note, $files, &$stored): array {
                $task = $this->locked($task);

                if (! in_array($task->status, [TaskStatus::New, TaskStatus::InProgress], true)) {
                    throw new TaskException(self::CANNOT_SUBMIT);
                }

                if ($task->requires_attachment && $files === []) {
                    throw ValidationException::withMessages(['attachments' => self::FILE_REQUIRED]);
                }

                $task->markSeen($by);

                if ($task->status === TaskStatus::New) {
                    $task->started_at = now();
                    $task->record(TaskEventType::Started, $by);
                }

                $submission = $task->submissions()->create([
                    'submitted_by' => $task->assignee_id,
                    'note'         => $note,
                    'submitted_at' => now(),
                    'submitted_on' => $this->calendar->today(),
                ]);

                foreach ($files as $file) {
                    $stored[] = $this->files->store($file, $submission, $by)->path;
                }

                $task->status = TaskStatus::Submitted;
                $task->save();
                $task->record(TaskEventType::Submitted, $by, ['submission_id' => $submission->id]);

                return [$task, $submission];
            });
        } catch (Throwable $e) {
            $this->files->deleteFiles($stored);

            throw $e;
        }

        $this->notifier->submitted($task, $this->people->reviewerOf($task));

        return $submission;
    }

    public function accept(Task $task, TaskSubmission $submission, User $by): Task
    {
        $this->assertReviewer($task, $by);

        $task = DB::transaction(function () use ($task, $submission, $by): Task {
            $task = $this->decidable($task, $submission);

            $submission->update([
                'outcome'    => SubmissionOutcome::Accepted,
                'decided_by' => $by->employee_id,
                'decided_at' => now(),
            ]);

            $task->update([
                'status'  => TaskStatus::Done,
                'done_on' => $submission->submitted_on->toDateString(),
                'done_at' => now(),
            ]);
            $task->record(TaskEventType::Accepted, $by, ['submission_id' => $submission->id]);

            return $task;
        });

        $this->notifier->accepted($task);

        return $task;
    }

    public function return(Task $task, TaskSubmission $submission, User $by, string $reason): Task
    {
        $this->assertReviewer($task, $by);

        $task = DB::transaction(function () use ($task, $submission, $by, $reason): Task {
            $task = $this->decidable($task, $submission);

            $submission->update([
                'outcome'       => SubmissionOutcome::Returned,
                'decided_by'    => $by->employee_id,
                'decided_at'    => now(),
                'return_reason' => $reason,
            ]);

            $task->update(['status' => TaskStatus::InProgress]);
            $task->record(TaskEventType::Returned, $by, ['submission_id' => $submission->id, 'reason' => $reason]);

            return $task;
        });

        $this->notifier->returned($task, $reason);

        return $task;
    }

    private function assertAssignee(Task $task, User $by): void
    {
        if (! $this->abilities->isAssignee($task, $this->abilities->employeeOf($by))) {
            throw TaskException::forbidden();
        }
    }

    private function assertReviewer(Task $task, User $by): void
    {
        if (! $this->abilities->isReviewer($this->people->reviewerOf($task), $this->abilities->employeeOf($by))) {
            throw TaskException::forbidden();
        }
    }

    /**
     * The task re-read under a row lock. The evaluation's lock does not stop
     * the work (plan Q13): the result it fixed is read from `locked_at`.
     */
    private function locked(Task $task): Task
    {
        return Task::query()->lockForUpdate()->findOrFail($task->id);
    }

    /**
     * The task, locked, waiting on this very submission, with no extension
     * left to answer first (plan D3).
     */
    private function decidable(Task $task, TaskSubmission $submission): Task
    {
        $task = $this->locked($task);
        $submission->refresh();
        $latest = $task->submissions()->max('id');

        if ($task->status !== TaskStatus::Submitted || $submission->outcome !== null || (int) $latest !== (int) $submission->id) {
            throw new TaskException(self::ALREADY_DECIDED);
        }

        if ($this->abilities->hasPendingExtension($task)) {
            throw new TaskException(self::EXTENSION_FIRST);
        }

        return $task;
    }
}
