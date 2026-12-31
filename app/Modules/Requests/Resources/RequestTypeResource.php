<?php

declare(strict_types=1);

namespace App\Modules\Requests\Resources;

use App\Modules\Departments\Models\Department;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Requests\Support\RequestRoute;
use Illuminate\Support\Collection;

/** The types as HR manages them (administrative requests design §8). */
final class RequestTypeResource
{
    /**
     * @param  Collection<int, AdministrativeRequestType>  $types  with `requests_exists`
     * @return list<array<string, mixed>>
     */
    public static function list(Collection $types): array
    {
        $ids = $types->pluck('route')->flatten(1)->filter(static fn (mixed $entry): bool => is_array($entry))->pluck('unit')->unique();
        $units = $ids->isEmpty() ? new Collection : Department::withTrashed()->with('manager')->findMany($ids)->keyBy('id');

        $hr = Department::query()->with('manager')->where('code', RequestRoute::hrUnitCode())->first();

        return $types->map(static fn (AdministrativeRequestType $type): array => self::one($type, $units, $hr))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function of(AdministrativeRequestType $type): array
    {
        return self::list(collect([$type->loadExists('requests')]))[0];
    }

    /**
     * @param  Collection<int, Department>  $units
     * @return array<string, mixed>
     */
    private static function one(AdministrativeRequestType $type, Collection $units, ?Department $hr): array
    {
        $problems = array_map(static fn (string|array $entry): ?string => match (true) {
            is_array($entry)            => self::problem($units->get($entry['unit'])),
            $entry === RequestRoute::HR => self::problem($hr),
            default                     => null,   // each person's own manager
        }, $type->route);

        return [
            'id'          => $type->id,
            'key'         => $type->key?->value,
            'name'        => $type->name,
            'description' => $type->description,
            'route'       => array_map(static fn (string|array $entry): array => self::entry($entry, $units), $type->route),
            'attachment'  => $type->attachment->toArray(),
            'is_active'   => $type->is_active,
            'built_in'    => $type->isBuiltIn(),
            'used'        => (bool) $type->requests_exists,
            'problem'     => array_values(array_filter($problems))[0] ?? null,
        ];
    }

    /**
     * @param  string|array{unit: int}  $entry
     * @param  Collection<int, Department>  $units
     * @return array{kind: string, unit: array{id: int, name: string}|null, label: string}
     */
    private static function entry(string|array $entry, Collection $units): array
    {
        if (is_array($entry)) {
            $name = $units->get($entry['unit'])?->name ?? 'وحدة لم تعد موجودة';

            return ['kind' => 'unit', 'unit' => ['id' => $entry['unit'], 'name' => $name], 'label' => "مدير {$name}"];
        }

        return ['kind' => $entry, 'unit' => null, 'label' => $entry === RequestRoute::MANAGER ? 'المدير المباشر' : 'مدير الموارد البشرية'];
    }

    /** Why nobody can send it today. */
    private static function problem(?Department $unit): ?string
    {
        return match (true) {
            $unit === null || $unit->trashed() => 'الوحدة لم تعد موجودة.',
            $unit->manager === null            => "لا مدير لوحدة «{$unit->name}».",
            default                            => null,
        };
    }
}
