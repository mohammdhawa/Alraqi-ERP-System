<?php

declare(strict_types=1);

namespace App\Modules\Departments\Support;

use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;

/**
 * Where a unit sits, as HR writes it: إدارة، قسم، مكتب. Every unit in one
 * read, the dissolved included, since people may still be in them.
 */
final class UnitPath
{
    /** @param  array<int, Department>  $units  by id */
    private function __construct(private readonly array $units) {}

    public static function load(): self
    {
        return new self(Department::withTrashed()->get(['id', 'name', 'level', 'parent_id', 'deleted_at'])->keyBy('id')->all());
    }

    /** @return array{division: ?string, section: ?string, office: ?string} */
    public function of(?int $unitId): array
    {
        $chain = $this->upFrom($unitId);
        $division = $this->divisionOf($unitId);
        $at = static function (DepartmentLevel $level) use ($chain, $division): ?string {
            foreach ($chain as $unit) {
                if ($unit->level === $level && ! $unit->is($division)) {
                    return $unit->name;
                }
            }

            return null;
        };

        return [
            'division' => $division?->name,
            'section'  => $at(DepartmentLevel::Section),
            'office'   => $at(DepartmentLevel::Office),
        ];
    }

    /**
     * The unit just under الإدارة العامة on the way up, whatever its level, so
     * that nobody falls out of a count by division; الإدارة العامة itself for
     * those directly in it.
     */
    public function divisionOf(?int $unitId): ?Department
    {
        $chain = $this->upFrom($unitId);
        $last = array_pop($chain);

        return $last?->level === DepartmentLevel::GeneralAdministration && $chain !== [] ? end($chain) : $last;
    }

    /** @return list<Department> the unit, then each above it */
    private function upFrom(?int $unitId): array
    {
        $chain = [];

        // As many hops as there are levels: a cycle in the data ends here too.
        foreach (DepartmentLevel::cases() as $_) {
            $unit = $this->units[$unitId ?? 0] ?? null;
            if ($unit === null) {
                break;
            }
            $chain[] = $unit;
            $unitId = $unit->parent_id === null ? null : (int) $unit->parent_id;
        }

        return $chain;
    }
}
