<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAssignment;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Support\CyclePerson;
use App\Shared\Services\ManagementChain;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Who a cycle evaluates, in which unit and by whom (evaluation design §7.1;
 * plan F6, F7). Readiness and the start both ask here, so they cannot differ.
 *
 * THE BOARD. مجلس الإدارة is المدير العام and the managers of the إدارات,
 * some of them filed in its unit. A manager therefore counts in the unit they
 * manage, wherever they are filed, and nobody is evaluated by the board's
 * unit: someone filed there who manages nothing goes to المدير العام.
 */
class CyclePeople
{
    public function __construct(
        private readonly ManagementChain $chain,
        private readonly UnitManagers $managers,
    ) {}

    /** @return Collection<int, CyclePerson> keyed by employee id, in that order */
    public function for(PerformanceCycle $cycle): Collection
    {
        $starts = $cycle->starts_on->toDateString();
        $ends = $cycle->ends_on->toDateString();

        // Every unit once, dissolved ones included: someone may have worked in
        // one that has gone since.
        $units = Department::withTrashed()->get()->keyBy('id');
        $managed = $this->managedUnits($units);
        $covered = $cycle->units->isEmpty() ? null : array_fill_keys(Department::subtreeIds($cycle->units->modelKeys()), true);

        $people = [];
        $asking = new EloquentCollection;

        foreach ($this->employedBetween($starts, $ends) as $employee) {
            $from = max($starts, $employee->hire_date?->toDateString() ?? $starts);
            $to = min($ends, $employee->termination_date?->toDateString() ?? $ends);
            $posting = $this->postingOn($employee, $to);
            $unit = $units[$this->placement($employee, $posting, $managed)] ?? null;

            if ($from > $to || ($covered !== null && ! isset($covered[$unit?->id]))) {
                continue;
            }

            $people[$employee->id] = [$employee, $from, $to, $unit, $posting?->job_title_id ?? $employee->job_title_id];

            // The chain reads the employee's own unit. It is asked about a
            // copy standing where they count; the employee is never changed.
            // One who has risen above that unit since is asked about from the
            // unit they manage: nobody is evaluated by someone under them.
            $over = array_filter(ManagersToday::pathUp($units, $unit?->id), static fn (Department $above): bool => $above->id === ($managed[$employee->id] ?? null));
            $copy = clone $employee;
            $copy->department_id = $this->isBoard($unit) ? $this->rootId($units) : (Arr::first($over) ?? $unit)?->id;
            $asking->push($copy);
        }

        $evaluators = $this->chain->attachTo($asking);

        return collect($people)->map(fn (array $row, int $id): CyclePerson => new CyclePerson(
            employee: $row[0],
            from: $row[1],
            to: $row[2],
            departmentId: $row[3]?->id,
            divisionId: $this->divisionOf($row[3], $units)?->id,
            jobTitleId: $row[4],
            evaluatorId: $this->pastTheBoard(($evaluators[$id] ?? null)?->id, $row[3], $units),
            asManager: $row[3] !== null && ($managed[$id] ?? null) === $row[3]->id,
            boardOnly: $this->isBoard($row[3]),
        ));
    }

    /**
     * منتهي الخدمة with no last day of work: nobody can say whether they
     * worked in the quarter, so no cycle takes them until HR dates it.
     *
     * @return EloquentCollection<int, Employee>
     */
    public function undated(): EloquentCollection
    {
        return Employee::query()->where('status', EmployeeStatus::Terminated)->whereNull('termination_date')->orderBy('id')->get();
    }

    /**
     * Still نشط or موقوف, though their last day of work has passed — someone
     * back at work, most likely. Attendance and every later cycle read them as
     * gone until HR clears the date.
     *
     * @return EloquentCollection<int, Employee>
     */
    public function departedButActive(string $today): EloquentCollection
    {
        return Employee::query()->where('status', '!=', EmployeeStatus::Terminated)->whereDate('termination_date', '<', $today)->orderBy('id')->get();
    }

    /**
     * Everyone who worked any day of the period but المدير العام, whom nobody
     * evaluates. A deletion proves no departure — it is also how HR corrects a
     * wrong number — so someone who left counts only with a last day of work.
     *
     * @return EloquentCollection<int, Employee> with the postings begun by its end
     */
    private function employedBetween(string $starts, string $ends): EloquentCollection
    {
        return Employee::withTrashed()
            ->whereKeyNot($this->managers->generalManager()?->id ?? 0)
            ->where(static fn (Builder $query) => $query->whereNull('hire_date')->orWhereDate('hire_date', '<=', $ends))
            ->where(static fn (Builder $query) => $query
                ->whereDate('termination_date', '>=', $starts)
                ->orWhere(static fn (Builder $still) => $still->whereNull('termination_date')->whereNull('deleted_at')
                    ->where('status', '!=', EmployeeStatus::Terminated)))
            ->with(['assignments' => static fn ($query) => $query->whereDate('from_date', '<=', $ends)])
            ->orderBy('id')->get();
    }

    /** The posting they held on a day, from those loaded newest first. */
    private function postingOn(Employee $employee, string $date): ?EmployeeAssignment
    {
        return $employee->assignments->first(static fn (EmployeeAssignment $posting): bool => $posting->from_date->toDateString() <= $date
            && ($posting->to_date === null || $posting->to_date->toDateString() >= $date));
    }

    /**
     * Where they count (plan F6): the unit they manage, unless their unit has
     * changed since; else that day's posting; else, with nothing recorded for
     * the day, where they stand now. A posting naming no unit records nothing,
     * so placing them afterwards settles it.
     *
     * The units are compared, not whether the posting is still open: a new
     * title or grade closes a posting too, and moves nobody.
     *
     * @param  array<int, int>  $managed  employee id → unit id
     */
    private function placement(Employee $employee, ?EmployeeAssignment $posting, array $managed): ?int
    {
        if ($posting?->department_id === null) {
            return $managed[$employee->id] ?? $employee->department_id;
        }

        $unmoved = (int) $posting->department_id === (int) $employee->department_id;

        return $unmoved ? ($managed[$employee->id] ?? $posting->department_id) : $posting->department_id;
    }

    /**
     * Who manages what today, as `UnitManagers::unitOf()` reads it — live,
     * active units — but for the whole company at once, without the board's
     * unit, and counting someone who has left while their post still names
     * them.
     *
     * @param  Collection<int, Department>  $units
     * @return array<int, int> employee id → unit id
     */
    private function managedUnits(Collection $units): array
    {
        return $units
            ->filter(fn (Department $unit): bool => $unit->manager_id !== null && ! $unit->trashed() && ! $this->isBoard($unit)
                && ($unit->is_active || $unit->level === DepartmentLevel::GeneralAdministration))
            ->sortByDesc('id')
            ->mapWithKeys(static fn (Department $unit): array => [(int) $unit->manager_id => (int) $unit->id])
            ->all();
    }

    /**
     * The board is no step: from a unit under it, its recorded manager gives
     * way to المدير العام.
     *
     * @param  Collection<int, Department>  $units
     */
    private function pastTheBoard(?int $evaluatorId, ?Department $unit, Collection $units): ?int
    {
        $division = $this->divisionOf($unit, $units);

        return $evaluatorId !== null && $this->isBoard($division) && $evaluatorId === (int) $division?->manager_id
            ? $this->managers->generalManager()?->id
            : $evaluatorId;
    }

    /** @param  Collection<int, Department>  $units */
    private function divisionOf(?Department $unit, Collection $units): ?Department
    {
        for ($hops = count(DepartmentLevel::cases()); $unit !== null && $hops > 0; $hops--) {
            if ($unit->level->value <= DepartmentLevel::Division->value) {
                return $unit;
            }
            $unit = $units[$unit->parent_id] ?? null;
        }

        return null;
    }

    private function isBoard(?Department $unit): bool
    {
        return $unit !== null && $unit->code === config('performance.board_unit_code');
    }

    /** @param  Collection<int, Department>  $units */
    private function rootId(Collection $units): ?int
    {
        return $units->first(static fn (Department $unit): bool => $unit->level === DepartmentLevel::GeneralAdministration && ! $unit->trashed())?->id;
    }
}
