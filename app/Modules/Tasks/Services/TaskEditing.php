<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * The assigner's changes to a task (tasks design §6, T17): its text,
 * priority and file requirement until it is done, its collaborators, and
 * cancelling it — which المدير العام may also do (§4, Q3). Every change is in
 * the task's activity log.
 */
final class TaskEditing
{
    public const CLOSED = 'لا تُعدَّل مهمة منجزة أو ملغاة.';

    public const CANNOT_CANCEL = 'لا يمكن إلغاء المهمة في حالتها الحالية.';

    private const EDITABLE = ['title', 'description', 'priority', 'requires_attachment'];

    public function __construct(
        private readonly TaskAbilities $abilities,
        private readonly TaskCreation $creation,
        private readonly TaskNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(Task $task, User $by, array $changes): Task
    {
        $this->assertAssigner($task, $by);

        return DB::transaction(function () use ($task, $by, $changes): Task {
            $task = $this->openForChange($task);
            $diff = [];

            foreach (self::EDITABLE as $field) {
                if (! array_key_exists($field, $changes)) {
                    continue;
                }

                $old = $this->plain($task->{$field});
                $task->{$field} = $changes[$field];
                $new = $this->plain($task->{$field});

                if ($old !== $new) {
                    $diff[$field] = [$old, $new];
                }
            }

            if ($diff !== []) {
                $task->save();
                $task->record(TaskEventType::Edited, $by, ['changes' => $diff]);
            }

            return $task;
        });
    }

    /**
     * @param  array<int, int|string>  $employeeIds
     */
    public function addCollaborators(Task $task, User $by, array $employeeIds): Task
    {
        $this->assertAssigner($task, $by);

        $added = DB::transaction(function () use ($task, $by, $employeeIds): array {
            $task = $this->openForChange($task);
            $ids = $this->creation->collaborators($employeeIds, $task->assigner, $task->assignee, 'employee_ids');
            $present = $task->collaborators()->pluck('employee_id')->map(static fn (mixed $id): int => (int) $id)->all();
            $new = array_values(array_diff($ids, $present));

            foreach ($new as $id) {
                $task->collaborators()->create(['employee_id' => $id, 'added_by' => $task->assigned_by]);
                $task->record(TaskEventType::CollaboratorAdded, $by, ['employee_id' => $id]);
            }

            return $new;
        });

        $this->notifier->collaboratorsAdded($task, $added);

        return $task;
    }

    public function removeCollaborator(Task $task, User $by, Employee $employee): Task
    {
        $this->assertAssigner($task, $by);

        return DB::transaction(function () use ($task, $by, $employee): Task {
            $task = $this->openForChange($task);

            if ($task->collaborators()->where('employee_id', $employee->getKey())->delete() > 0) {
                $task->record(TaskEventType::CollaboratorRemoved, $by, ['employee_id' => (int) $employee->getKey()]);
            }

            return $task;
        });
    }

    public function cancel(Task $task, User $by, string $reason): Task
    {
        $me = $this->abilities->employeeOf($by);

        if (! $this->abilities->isAssigner($task, $me) && ! $this->abilities->isGeneralManager($me)) {
            throw TaskException::forbidden();
        }

        $task = DB::transaction(function () use ($task, $by, $reason): Task {
            $task = Task::query()->lockForUpdate()->findOrFail($task->id);
            $this->abilities->assertNotLocked($task);

            if (! $task->isOpen()) {
                throw new TaskException(self::CANNOT_CANCEL);
            }

            $task->update([
                'status'              => TaskStatus::Cancelled,
                'cancelled_at'        => now(),
                'cancelled_by'        => $by->getKey(),
                'cancellation_reason' => $reason,
            ]);

            $task->extensions()->where('status', ExtensionStatus::Pending->value)->update(['status' => ExtensionStatus::Withdrawn->value]);
            $task->record(TaskEventType::Cancelled, $by, ['reason' => $reason]);

            return $task;
        });

        $this->notifier->cancelled($task);

        return $task;
    }

    private function assertAssigner(Task $task, User $by): void
    {
        if (! $this->abilities->isAssigner($task, $this->abilities->employeeOf($by))) {
            throw TaskException::forbidden();
        }
    }

    /**
     * The task re-read under a row lock, still open. Edits and collaborators
     * change no counted result, so the evaluation's lock allows them (plan Q13).
     */
    private function openForChange(Task $task): Task
    {
        $task = Task::query()->lockForUpdate()->findOrFail($task->id);

        if (! $task->isOpen()) {
            throw new TaskException(self::CLOSED);
        }

        return $task;
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }
}
