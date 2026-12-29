<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskExtension;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Extensions (tasks design §6, T10): the assignee asks for a later date with
 * a reason while the task is new or in progress; the reviewer (§4) approves —
 * the due date moves, the original stays — or rejects. One pending at a time.
 * The assigner cannot move the date unasked.
 */
final class TaskExtensions
{
    public const NOT_OPEN = 'لا يُطلب التمديد إلا لمهمة جديدة أو قيد التنفيذ.';

    public const ONE_PENDING = 'يوجد طلب تمديد بانتظار القرار.';

    public const NOT_LATER = 'الموعد المطلوب يجب أن يكون بعد الموعد الحالي.';

    public const DECIDED = 'تم البت في طلب التمديد من قبل.';

    public function __construct(
        private readonly TaskAbilities $abilities,
        private readonly TaskPeople $people,
        private readonly TaskNotifier $notifier,
    ) {}

    public function request(Task $task, User $by, string $date, string $reason): TaskExtension
    {
        if (! $this->abilities->isAssignee($task, $this->abilities->employeeOf($by))) {
            throw TaskException::forbidden();
        }

        [$task, $extension] = DB::transaction(function () use ($task, $by, $date, $reason): array {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            $this->abilities->assertNotLocked($task);

            if (! in_array($task->status, [TaskStatus::New, TaskStatus::InProgress], true)) {
                throw new TaskException(self::NOT_OPEN);
            }

            if ($this->abilities->hasPendingExtension($task)) {
                throw new TaskException(self::ONE_PENDING);
            }

            $from = $task->due_date->toDateString();

            if ($date <= $from) {
                throw ValidationException::withMessages(['requested_due_date' => self::NOT_LATER]);
            }

            $task->markSeen($by);

            $extension = $task->extensions()->create([
                'requested_by'       => $task->assignee_id,
                'from_due_date'      => $from,
                'requested_due_date' => $date,
                'reason'             => $reason,
                'status'             => ExtensionStatus::Pending,
            ]);
            $task->record(TaskEventType::ExtensionRequested, $by, ['extension_id' => $extension->id, 'from' => $from, 'to' => $date]);

            return [$task, $extension];
        });

        $this->notifier->extensionRequested($task, $this->people->reviewerOf($task));

        return $extension;
    }

    public function approve(Task $task, TaskExtension $extension, User $by, ?string $note): Task
    {
        return $this->decide($task, $extension, $by, $note, ExtensionStatus::Approved);
    }

    public function reject(Task $task, TaskExtension $extension, User $by, ?string $note): Task
    {
        return $this->decide($task, $extension, $by, $note, ExtensionStatus::Rejected);
    }

    private function decide(Task $task, TaskExtension $extension, User $by, ?string $note, ExtensionStatus $outcome): Task
    {
        if (! $this->abilities->isReviewer($this->people->reviewerOf($task), $this->abilities->employeeOf($by))) {
            throw TaskException::forbidden();
        }

        $task = DB::transaction(function () use ($task, $extension, $by, $note, $outcome): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            $this->abilities->assertNotLocked($task);
            $extension->refresh();

            if ($extension->status !== ExtensionStatus::Pending) {
                throw new TaskException(self::DECIDED);
            }

            $extension->update([
                'status'        => $outcome,
                'decided_by'    => $by->employee_id,
                'decided_at'    => now(),
                'decision_note' => $note,
            ]);

            if ($outcome === ExtensionStatus::Approved) {
                $task->update(['due_date' => $extension->requested_due_date->toDateString()]);
            }

            $task->record(
                $outcome === ExtensionStatus::Approved ? TaskEventType::ExtensionApproved : TaskEventType::ExtensionRejected,
                $by,
                ['extension_id' => $extension->id],
            );

            return $task;
        });

        $this->notifier->extensionDecided($task, $outcome);

        return $task;
    }
}
