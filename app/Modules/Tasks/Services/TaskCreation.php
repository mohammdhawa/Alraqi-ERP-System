<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskPriority;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use App\Shared\Services\AttachmentStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A manager gives a task (tasks design §4, §6): to someone in their unit's
 * subtree, never themself. The task keeps the assignee's unit at assignment
 * (Q4) and its first due date (§5.1).
 */
final class TaskCreation
{
    public const CANNOT_ASSIGN = 'لا يمكنك إسناد مهمة إلى هذا الموظف.';

    public const PARTY_AS_COLLABORATOR = 'المنفّذ والمُسند لا يُضافان متعاوناً.';

    public const NOT_A_COLLABORATOR = 'المتعاون يجب أن يكون موظفاً نشطاً له حساب.';

    public function __construct(
        private readonly TaskPeople $people,
        private readonly AttachmentStore $files,
        private readonly TaskNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int, UploadedFile>  $files
     */
    public function create(User $by, array $input, array $files = []): Task
    {
        $assigner = $by->employee_id === null ? null : Employee::find($by->employee_id);
        $assignee = Employee::find($input['assignee_id']);

        if ($assigner === null || $assignee === null || ! $this->people->canAssign($assigner, $assignee)) {
            throw TaskException::forbidden(self::CANNOT_ASSIGN);
        }

        $collaborators = $this->collaborators($input['collaborator_ids'] ?? [], $assigner, $assignee);
        $stored = [];

        try {
            $task = DB::transaction(function () use ($by, $input, $files, $assigner, $assignee, $collaborators, &$stored): Task {
                $task = Task::create([
                    'title'               => $input['title'],
                    'description'         => $input['description'] ?? null,
                    'priority'            => $input['priority'] ?? TaskPriority::Normal->value,
                    'status'              => TaskStatus::New,
                    'assigned_by'         => $assigner->getKey(),
                    'assignee_id'         => $assignee->getKey(),
                    'department_id'       => $assignee->department_id,
                    'due_date'            => $input['due_date'],
                    'original_due_date'   => $input['due_date'],
                    'requires_attachment' => (bool) ($input['requires_attachment'] ?? false),
                ]);

                foreach ($collaborators as $id) {
                    $task->collaborators()->create(['employee_id' => $id, 'added_by' => $assigner->getKey()]);
                }

                foreach ($files as $file) {
                    $stored[] = $this->files->store($file, $task, $by)->path;
                }

                $task->record(TaskEventType::Created, $by, $collaborators === [] ? [] : ['collaborator_ids' => $collaborators]);

                return $task;
            });
        } catch (Throwable $e) {
            $this->files->deleteFiles($stored);

            throw $e;
        }

        $this->notifier->assigned($task);
        $this->notifier->collaboratorsAdded($task, $collaborators);

        return $task->fresh();
    }

    /**
     * The collaborators a task may have: on duty with an account, never its
     * assignee or assigner (§5.4, plan D2).
     *
     * @param  array<int, int|string>  $ids
     * @param  string  $field  the request field a refusal is reported on
     * @return array<int, int>
     */
    public function collaborators(array $ids, Employee $assigner, Employee $assignee, string $field = 'collaborator_ids'): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if (in_array((int) $assigner->getKey(), $ids, true) || in_array((int) $assignee->getKey(), $ids, true)) {
            throw ValidationException::withMessages([$field => self::PARTY_AS_COLLABORATOR]);
        }

        foreach ($ids as $id) {
            $employee = Employee::find($id);

            if ($employee === null || ! $this->people->canCollaborate($employee)) {
                throw ValidationException::withMessages([$field => self::NOT_A_COLLABORATOR]);
            }
        }

        return $ids;
    }
}
