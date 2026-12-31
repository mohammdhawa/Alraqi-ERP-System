<?php

declare(strict_types=1);

namespace App\Modules\Requests\Services;

use App\Modules\HR\Models\Employee;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Requests\Support\DataChange;
use App\Modules\Requests\Support\RequestRoute;
use Illuminate\Support\Collection;

/** The types of request there are (administrative requests design §4, §8). */
class RequestTypes
{
    public const NOT_OFFERED = 'هذا النوع من الطلبات غير متاح الآن.';

    public function __construct(private readonly RequestRoute $route) {}

    /** The one of this id, while this person may ask for it. */
    public function offered(int $id, Employee $employee): ?AdministrativeRequestType
    {
        $type = AdministrativeRequestType::query()->active()->find($id);

        return $type !== null && $this->route->offers($type, $employee) ? $type : null;
    }

    /** @return Collection<int, AdministrativeRequestType> the built-in ones first, then by name */
    public function offeredTo(Employee $employee): Collection
    {
        return self::ordered(AdministrativeRequestType::query()->active()->get())
            ->filter(fn (AdministrativeRequestType $type): bool => $this->route->offers($type, $employee))->values();
    }

    /**
     * What the form of each needs.
     *
     * @return list<array<string, mixed>>
     */
    public function describeFor(Employee $employee): array
    {
        $waiting = AdministrativeRequest::query()->where('employee_id', $employee->getKey())->inState(RequestStatus::Pending)->distinct()->pluck('type_id')->all();

        return $this->offeredTo($employee)->map(static fn (AdministrativeRequestType $type): array => [
            'id'          => $type->id,
            'key'         => $type->key?->value,
            'name'        => $type->name,
            'description' => $type->description,
            'attachment'  => $type->attachment->toArray(),
            'form'        => $type->key?->form() ?? 'text',
            'waiting'     => $type->key?->oneAtATime() === true && in_array($type->id, $waiting, true),
            ...($type->key === RequestKind::DataChange ? ['current' => DataChange::current($employee), 'options' => DataChange::options()] : []),
        ])->all();
    }

    /**
     * The built-in ones first, then by name.
     *
     * @param  Collection<int, AdministrativeRequestType>  $types
     * @return Collection<int, AdministrativeRequestType>
     */
    public static function ordered(Collection $types): Collection
    {
        return $types->sortBy([
            static fn (AdministrativeRequestType $a, AdministrativeRequestType $b): int => $b->isBuiltIn() <=> $a->isBuiltIn(),
            static fn (AdministrativeRequestType $a, AdministrativeRequestType $b): int => $a->isBuiltIn() ? $a->id <=> $b->id : $a->name <=> $b->name,
        ])->values();
    }
}
