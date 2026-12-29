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
use App\Modules\Tasks\Models\TaskSeries;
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
     * @param  ?int  $improvementPlanId  the plan it is in; only the evaluation's own page names one, never the request
     */
    public function create(User $by, array $input, array $files = [], ?int $improvementPlanId = null): Task
    {
        $assigner = $by->employee_id === null ? null : Employee::find($by->employee_id);
        $assignee = Employee::find($input['assignee_id']);

        if ($assigner === null || $assignee === null || ! $this->people->canAssign($assigner, $assignee)) {
            throw TaskException::forbidden(self::CANNOT_ASSIGN);
        }

        $collaborators = $this->collaborators($input['collaborator_ids'] ?? [], $assigner, $assignee);
        $stored = [];

        try {
            $task = DB::transaction(function () use ($by, $input, $files, $improvementPlanId, $assigner, $assignee, $collaborators, &$stored): Task {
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
                    'improvement_plan_id' => $improvementPlanId,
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
     * One occurrence of a series (§8): an ordinary task with the series'
     * fields, due on `$due`, in the assignee's current unit (E9), made by no
     * one (the actor is the system). Collaborators no longer available are
     * left off this occurrence (E5). The series' files are not copied: the
     * occurrence shows them (Q9). The caller has checked that the assigner
     * may still assign and the assignee is on duty. Notifications follow the
     * commit.
     */
    public function createOccurrence(TaskSeries $series, string $due): Task
    {
        $assigner = (int) $series->assigned_by;
        $assignee = Employee::findOrFail($series->assignee_id);

        $collaborators = array_values(array_filter(
            array_map('intval', $series->collaborator_ids ?? []),
            function (int $id) use ($assigner, $assignee): bool {
                $employee = $id === $assigner || $id === (int) $assignee->getKey() ? null : Employee::find($id);

                return $employee !== null && $this->people->canCollaborate($employee);
            },
        ));

        $task = DB::transaction(function () use ($series, $due, $assigner, $assignee, $collaborators): Task {
            $task = Task::create([
                'title'               => $series->title,
                'description'         => $series->description,
                'priority'            => $series->priority,
                'status'              => TaskStatus::New,
                'assigned_by'         => $assigner,
                'assignee_id'         => $assignee->getKey(),
                'department_id'       => $assignee->department_id,
                'due_date'            => $due,
                'original_due_date'   => $due,
                'requires_attachment' => $series->requires_attachment,
                'series_id'           => $series->id,
            ]);

            foreach ($collaborators as $id) {
                $task->collaborators()->create(['employee_id' => $id, 'added_by' => $assigner]);
            }

            $task->record(TaskEventType::Created, null, ['series_id' => $series->id]);

            return $task;
        });

        DB::afterCommit(function () use ($task, $collaborators): void {
            $this->notifier->assigned($task);
            $this->notifier->collaboratorsAdded($task, $collaborators);
        });

        return $task;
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
