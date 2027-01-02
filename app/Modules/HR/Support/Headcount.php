<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use Illuminate\Support\Collection;

/**
 * People by إدارة and employment type: the table of HR's home, and of the
 * employees file (its design §4.1, §6.4).
 */
final class Headcount
{
    /**
     * Divisions by name, then those directly in الإدارة العامة, then those in
     * no unit. `counts` follows the order of `types`.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array{
     *     types: list<array{value: ?int, label: string}>,
     *     rows: list<array{unit: ?array{id: int, name: string}, with_sub_units: bool, linked: bool, counts: list<int>, total: int}>,
     *     totals: array{counts: list<int>, total: int},
     * }
     */
    public static function of(Collection $employees, UnitPath $units): array
    {
        $types = EmploymentType::options();
        if ($employees->contains(static fn (Employee $employee): bool => $employee->employment_type === null)) {
            $types[] = ['value' => null, 'label' => 'غير محدد'];
        }

        $count = static fn (Collection $people): array => array_map(
            static fn (array $type): int => $people->filter(static fn (Employee $one): bool => $one->employment_type?->value === $type['value'])->count(),
            $types,
        );

        $rows = $employees
            ->groupBy(static fn (Employee $employee): int => (int) $units->divisionOf(self::unitOf($employee))?->getKey())
            ->map(static function (Collection $people) use ($units, $count): array {
                $unit = $units->divisionOf(self::unitOf($people->first()));
                $isTop = $unit?->level === DepartmentLevel::GeneralAdministration;

                return [
                    'order' => [$unit === null ? 2 : (int) $isTop, (string) $unit?->name],
                    'row'   => [
                        'unit'           => $unit === null ? null : ['id' => (int) $unit->getKey(), 'name' => $unit->name],
                        'with_sub_units' => $unit !== null && ! $isTop,
                        // The lists refuse a unit that is gone.
                        'linked' => $unit !== null && ! $unit->trashed(),
                        'counts' => $count($people),
                        'total'  => $people->count(),
                    ],
                ];
            })
            ->sortBy('order')->pluck('row')->all();

        return [
            'types'  => $types,
            'rows'   => $rows,
            'totals' => ['counts' => $count($employees), 'total' => $employees->count()],
        ];
    }

    private static function unitOf(Employee $employee): ?int
    {
        return $employee->department_id === null ? null : (int) $employee->department_id;
    }
}
