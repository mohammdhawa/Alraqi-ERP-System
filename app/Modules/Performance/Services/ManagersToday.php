<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who manages whom today, as the evaluation counts it: a manager stands in
 * the unit they manage, wherever they are filed, under whoever manages a unit
 * above it; and the board's unit is no step. For what follows today's manager,
 * such as improvement plans (plan H12).
 */
class ManagersToday
{
    public function __construct(private readonly UnitManagers $managers) {}

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, ?int> employee id → whoever manages them, an employee
     */
    public function of(Collection $employees): array
    {
        $units = Department::withTrashed()->get()->keyBy('id');
        $managing = $this->managers->unitsOfAll($units);

        return $employees->mapWithKeys(static function (Employee $employee) use ($units, $managing): array {
            $own = $managing[$employee->id] ?? null;
            foreach (self::pathUp($units, $own === null ? $employee->department_id : $units[$own]->parent_id) as $unit) {
                $manager = (int) $unit->manager_id;
                if ($manager !== $employee->id && ($managing[$manager] ?? null) === $unit->id && $unit->code !== config('performance.board_unit_code')) {
                    return [$employee->id => $manager];
                }
            }

            return [$employee->id => null];
        })->all();
    }

    /**
     * Those under this manager today.
     *
     * @param  Builder<Employee>  $employees
     */
    public function under(Builder $employees, ?Employee $manager): void
    {
        $unit = $manager === null ? null : $this->managers->unitOf($manager);
        if ($unit === null || $unit->code === config('performance.board_unit_code')) {
            $employees->whereRaw('1 = 0');

            return;
        }

        $managing = $this->managers->unitsOfAll(Department::query()->get()->keyBy('id'));
        $below = array_fill_keys(Department::subtreeIds([$unit->id]), true);
        $managers = array_keys(array_filter($managing, static fn (int $managed): bool => $managed !== $unit->id && isset($below[$managed])));

        $employees->where(static fn (Builder $either) => $either->whereIn('id', $managers)
            ->orWhere(static fn (Builder $filed) => $filed->whereIn('department_id', array_keys($below))->whereNotIn('id', array_keys($managing))));
    }

    /**
     * The unit and those over it, dissolved ones included: the climb goes
     * through them.
     *
     * @param  Collection<int, Department>  $units  by id
     * @return list<Department>
     */
    public static function pathUp(Collection $units, ?int $unitId): array
    {
        $path = [];
        for ($unit = $units[$unitId] ?? null; $unit !== null && ! isset($path[$unit->id]); $unit = $units[$unit->parent_id] ?? null) {
            $path[$unit->id] = $unit;
        }

        return array_values($path);
    }
}
