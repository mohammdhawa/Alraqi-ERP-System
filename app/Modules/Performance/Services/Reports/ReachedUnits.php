<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services\Reports;

use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Services\ManagersToday;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The tree drawn over the people a reader reaches (evaluation design §13;
 * plan R9): the one rule for the units reported and the units offered.
 */
class ReachedUnits
{
    public function __construct(private readonly UnitManagers $managers) {}

    /**
     * These units and those above them, up to where they meet, or to the unit
     * the reader manages if that is above: by depth, then name.
     *
     * @param  Collection<int, Department>  $tree  every unit by id, dissolved ones too
     * @param  array<int, int>  $unitIds
     * @return list<int>
     */
    public function listed(Collection $tree, array $unitIds, ?Employee $reader): array
    {
        $paths = array_values(array_filter(array_map(static fn (int $unitId): array => self::idsUp($tree, $unitId), array_values(array_unique($unitIds)))));
        if ($paths === []) {
            return [];
        }

        $top = self::meeting($paths);
        $managed = $reader === null ? null : $this->managers->unitOf($reader);
        if ($managed !== null && in_array($managed->id, self::idsUp($tree, $top), true) && $managed->code !== config('performance.board_unit_code')) {
            $top = $managed->id;
        }

        $listed = [];
        foreach ($paths as $path) {
            foreach ($path as $unitId) {
                $listed[$unitId] = count(self::idsUp($tree, $unitId));
                if ($unitId === $top) {
                    break;
                }
            }
        }
        uksort($listed, static fn (int $a, int $b): int => [$listed[$a], $tree[$a]->name, $a] <=> [$listed[$b], $tree[$b]->name, $b]);

        return array_keys($listed);
    }

    /** @return array{id: int, name: string, parent_id: ?int, dissolved: bool} */
    public static function described(Department $unit): array
    {
        return [
            'id'        => (int) $unit->id,
            'name'      => $unit->name,
            'parent_id' => $unit->parent_id === null ? null : (int) $unit->parent_id,
            'dissolved' => $unit->trashed(),
        ];
    }

    /**
     * @param  Collection<int, Department>  $tree
     * @return list<int> the unit and those over it
     */
    public static function idsUp(Collection $tree, int $unitId): array
    {
        return array_map(static fn (Department $unit): int => $unit->id, ManagersToday::pathUp($tree, $unitId));
    }

    /**
     * The deepest unit on every path.
     *
     * @param  list<list<int>>  $paths  each from a unit up to the root
     */
    private static function meeting(array $paths): int
    {
        $shared = count($paths) === 1 ? $paths[0] : array_intersect(...$paths);

        return (int) Arr::first($paths[0], static fn (int $unitId): bool => in_array($unitId, $shared, true));
    }
}
