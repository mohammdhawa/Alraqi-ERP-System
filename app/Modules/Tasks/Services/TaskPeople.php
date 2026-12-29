<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Models\Task;
use App\Shared\Services\ManagementChain;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Who may do what with a task (tasks design §4). Assigning follows the org
 * tree (T5): a unit's manager assigns within its subtree; المدير العام manages
 * the root, so his subtree is the company. No permission makes anyone a
 * manager. Who manages which unit is Documents' `UnitManagers` (one unit per
 * manager, an inactive unit manages nothing but the root); who manages a
 * person is `ManagementChain`. Nothing here walks the tree a second way.
 *
 * The chain's answer is taken as it is: a terminated manager still named on a
 * unit is its manager until HR vacates the post, as in approvals and
 * documents.
 */
final class TaskPeople
{
    public function __construct(
        private readonly UnitManagers $units,
        private readonly ManagementChain $chain,
    ) {}

    /** The one unit this employee manages, if any. */
    public function unitOf(Employee $manager): ?Department
    {
        return $this->units->unitOf($manager);
    }

    public function isGeneralManager(Employee $employee): bool
    {
        return ! $employee->trashed() && $this->units->generalManager()?->getKey() === $employee->getKey();
    }

    /**
     * The people this manager may give a task to: on duty (نشط) with an
     * active account, in their unit's subtree, never themself (plan D2).
     *
     * @return Builder<Employee>
     */
    public function assignable(Employee $manager): Builder
    {
        $unit = $this->unitOf($manager);

        $query = $this->onDuty(Employee::query())->whereKeyNot($manager->getKey());

        return $unit === null
            ? $query->whereRaw('1 = 0')
            : $query->whereIn('department_id', Department::subtreeIds([(int) $unit->id]));
    }

    public function canAssign(Employee $manager, Employee $assignee): bool
    {
        return $this->manages($manager, $assignee) && $this->isOnDuty($assignee);
    }

    /**
     * The manager manages a unit whose subtree holds the employee's current
     * unit — whatever the employee's status. Never oneself; never a deleted
     * manager. A terminated manager who still holds the post still manages
     * (the chain's rule, as everywhere else).
     */
    public function manages(Employee $manager, Employee $employee): bool
    {
        if ($manager->trashed() || (int) $manager->getKey() === (int) $employee->getKey() || $employee->department_id === null) {
            return false;
        }

        $unit = $this->unitOf($manager);

        return $unit !== null && in_array(
            (int) $employee->department_id,
            array_map('intval', Department::subtreeIds([(int) $unit->id])),
            true,
        );
    }

    /** نشط, with an active account (plan D2). */
    public function isOnDuty(Employee $employee): bool
    {
        return $this->onDuty(Employee::query())->whereKey($employee->getKey())->exists();
    }

    /** May follow a task: on duty with an active account, any unit (D2). */
    public function canCollaborate(Employee $employee): bool
    {
        return $this->isOnDuty($employee);
    }

    /**
     * Whom this person may add to a task: everyone `canCollaborate` accepts,
     * in any unit, but themself.
     *
     * @return Builder<Employee>
     */
    public function collaborators(Employee $by): Builder
    {
        return $this->onDuty(Employee::query())->whereKeyNot($by->getKey());
    }

    /**
     * Who accepts, returns and decides extensions for each task (§4, Q2): the
     * assigner while they are on duty and the assignee's CURRENT unit is in
     * their unit's subtree; otherwise the assignee's manager by the chain.
     * Resolved when read, never stored. A fixed number of queries, whatever
     * the number of tasks.
     *
     * @param  Collection<int, Task>  $tasks
     * @return array<int, Employee|null> keyed by task id
     */
    public function reviewersOf(Collection $tasks): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        $tasks = new EloquentCollection($tasks->all());
        $tasks->loadMissing(['assigner', 'assignee']);

        $ancestors = $this->ancestorsOf($tasks->pluck('assignee.department_id')->filter()->unique()->all());
        $managed = $this->managedUnits($tasks->pluck('assigned_by')->unique()->all());

        $reviewers = [];
        $needChain = [];

        foreach ($tasks as $task) {
            $assigner = $task->assigner;
            $unitId = $managed[(int) $task->assigned_by] ?? null;
            $path = $ancestors[(int) $task->assignee?->department_id] ?? [];

            if ($assigner !== null && ! $assigner->trashed() && $assigner->status === EmployeeStatus::Active
                && $unitId !== null && in_array($unitId, $path, true)) {
                $reviewers[$task->id] = $assigner;
            } else {
                $needChain[$task->id] = $task->assignee;
            }
        }

        if ($needChain !== []) {
            $people = new EloquentCollection(collect($needChain)->filter()->unique(static fn (Employee $e) => $e->getKey())->values()->all());
            $managers = $this->chain->attachTo($people);

            foreach ($needChain as $taskId => $assignee) {
                $reviewers[$taskId] = $assignee === null ? null : ($managers[$assignee->getKey()] ?? null);
            }
        }

        return $reviewers;
    }

    public function reviewerOf(Task $task): ?Employee
    {
        return $this->reviewersOf(collect([$task]))[$task->id] ?? null;
    }

    /**
     * The tasks this account may open (§4): its employee's own, assigned or
     * followed, and every task whose unit is in the subtree of the unit they
     * manage — المدير العام's is the whole company. An account with no
     * employee sees none.
     *
     * @return Builder<Task>
     */
    public function visibleTo(User $user): Builder
    {
        $query = Task::query();
        $employee = $user->employee_id === null ? null : Employee::find($user->employee_id);

        if ($employee === null) {
            return $query->whereRaw('1 = 0');
        }

        $unit = $this->unitOf($employee);
        $subtree = $unit === null ? [] : Department::subtreeIds([(int) $unit->id]);
        $id = (int) $employee->getKey();

        return $query->where(static function (Builder $where) use ($id, $subtree): void {
            $where->where('assignee_id', $id)
                ->orWhere('assigned_by', $id)
                ->orWhereHas('collaborators', static fn (Builder $c) => $c->where('employee_id', $id));

            if ($subtree !== []) {
                $where->orWhereIn('department_id', $subtree);
            }
        });
    }

    /**
     * @param  Builder<Employee>  $query
     * @return Builder<Employee>
     */
    private function onDuty(Builder $query): Builder
    {
        return $query->where('status', EmployeeStatus::Active->value)
            ->whereHas('user', static fn (Builder $user) => $user->where('is_active', true));
    }

    /**
     * Each unit with the ids of itself and its ancestors.
     *
     * @param  array<int, int|string>  $unitIds
     * @return array<int, array<int, int>>
     */
    private function ancestorsOf(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }

        $paths = [];

        foreach (Department::withTrashed()->withAncestors()->whereKey($unitIds)->get() as $unit) {
            $path = [];

            for ($node = $unit; $node !== null; $node = $node->parent) {
                $path[] = (int) $node->id;
            }

            $paths[(int) $unit->id] = $path;
        }

        return $paths;
    }

    /**
     * The unit each of these employees manages, by `UnitManagers::unitOf`'s
     * rule (a live unit that is active, or the root), in one query.
     *
     * @param  array<int, int|string>  $employeeIds
     * @return array<int, int> employee id → unit id
     */
    private function managedUnits(array $employeeIds): array
    {
        return Department::query()
            ->whereIn('manager_id', $employeeIds)
            ->where(static fn (Builder $query) => $query
                ->where('is_active', true)
                ->orWhere('level', DepartmentLevel::GeneralAdministration->value))
            ->orderByDesc('id')
            ->pluck('id', 'manager_id')
            ->mapWithKeys(static fn (mixed $unit, mixed $manager): array => [(int) $manager => (int) $unit])
            ->all();
    }
}
