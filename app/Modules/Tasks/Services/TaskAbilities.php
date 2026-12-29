<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;

/**
 * Who may do what to one task, now (tasks design §4 × §6). The role
 * predicates are what the services check first (403); the state is checked
 * after them (422, each act its own message). `for()` joins the two into the
 * flags a screen shows its buttons by, so the buttons and the server never
 * disagree.
 */
final class TaskAbilities
{
    public function __construct(private readonly TaskPeople $people) {}

    /** The caller's employee, or a 403: a task act is a person's act. */
    public function employeeOf(User $user): Employee
    {
        $employee = $user->employee_id === null ? null : Employee::find($user->employee_id);

        if ($employee === null) {
            throw TaskException::forbidden();
        }

        return $employee;
    }

    public function isAssigner(Task $task, ?Employee $employee): bool
    {
        return $employee !== null && (int) $task->assigned_by === (int) $employee->getKey();
    }

    public function isAssignee(Task $task, ?Employee $employee): bool
    {
        return $employee !== null && (int) $task->assignee_id === (int) $employee->getKey();
    }

    public function isCollaborator(Task $task, ?Employee $employee): bool
    {
        return $employee !== null && $task->collaborators()->where('employee_id', $employee->getKey())->exists();
    }

    public function isReviewer(?Employee $reviewer, ?Employee $employee): bool
    {
        return $employee !== null && $reviewer !== null && (int) $reviewer->getKey() === (int) $employee->getKey();
    }

    /** Assigner, assignee, collaborator — and the reviewer (plan D4). */
    public function isParty(Task $task, ?Employee $employee, ?Employee $reviewer): bool
    {
        return $this->isAssigner($task, $employee) || $this->isAssignee($task, $employee)
            || $this->isReviewer($reviewer, $employee) || $this->isCollaborator($task, $employee);
    }

    public function isGeneralManager(?Employee $employee): bool
    {
        return $employee !== null && $this->people->isGeneralManager($employee);
    }

    public function hasPendingExtension(Task $task): bool
    {
        return $task->extensions()->where('status', ExtensionStatus::Pending->value)->exists();
    }

    /**
     * The acts a lock refuses (§9.3; plan Q13, F7): cancel, delete, and an
     * extension asked or decided — each would change a counted result.
     */
    public function assertNotLocked(Task $task): void
    {
        if ($task->isLocked()) {
            throw new TaskException(TaskException::LOCKED);
        }
    }

    /**
     * @return array<string, bool>
     */
    public function for(Task $task, User $user, ?Employee $reviewer): array
    {
        $me = $user->employee_id === null ? null : Employee::find($user->employee_id);
        // A lock refuses only what would change a counted result (plan F7).
        $locked = $task->isLocked();
        $open = $task->isOpen();
        $working = in_array($task->status, [TaskStatus::New, TaskStatus::InProgress], true);
        $assigner = $this->isAssigner($task, $me);
        $assignee = $this->isAssignee($task, $me);
        $reviewing = $this->isReviewer($reviewer, $me);
        $pending = $this->hasPendingExtension($task);

        return [
            'can_edit'                 => $assigner && $open,
            'can_delete'               => $assigner && $task->seen_at === null && ! $locked,
            'can_cancel'               => ($assigner || $this->isGeneralManager($me)) && $open && ! $locked,
            'can_manage_collaborators' => $assigner && $open,
            'can_start'                => $assignee && $task->status === TaskStatus::New,
            'can_submit'               => $assignee && $working,
            'can_request_extension'    => $assignee && $working && ! $pending && ! $locked,
            'can_review'               => $reviewing && $task->status === TaskStatus::Submitted && ! $pending,
            'can_decide_extension'     => $reviewing && $pending && ! $locked,
            'can_comment'              => $this->isParty($task, $me, $reviewer),
        ];
    }
}
