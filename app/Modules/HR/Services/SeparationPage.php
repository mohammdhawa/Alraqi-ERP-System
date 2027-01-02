<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Resources\SeparationResource;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The end-of-service page (its design §12, §13): everyone's leavings by state,
 * and those who left with no reason on record. The reader's own is in neither
 * the rows nor the counts.
 *
 * @phpstan-type Filters array{reason?: int|string|null, department_id?: ?int, from?: ?string, to?: ?string, search?: ?string}
 */
class SeparationPage
{
    public const UNRECORDED = 'unrecorded';

    /** The page's tabs, as a client names them. */
    public const STATES = [
        'pending'        => SeparationStatus::Pending,
        'approved'       => SeparationStatus::Approved,
        'closed'         => SeparationStatus::Closed,
        'rejected'       => SeparationStatus::Rejected,
        'cancelled'      => SeparationStatus::Cancelled,
        self::UNRECORDED => null,
    ];

    public function __construct(private readonly HandoverList $handover) {}

    /**
     * @param  Filters  $filters  validated
     * @return LengthAwarePaginator<int, array<string, mixed>> the rows, rendered
     */
    public function rows(User $reader, string $state, array $filters, int $perPage, string $today): LengthAwarePaginator
    {
        if ($state === self::UNRECORDED) {
            return $this->listed($reader, $state, $filters)->paginate($perPage)->through(SeparationResource::unrecorded(...));
        }

        $page = $this->listed($reader, $state, $filters)->paginate($perPage);
        $open = self::STATES[$state]->isOpen() ? $this->handover->countsFor($page->pluck('employee_id')->map(intval(...))->all()) : [];

        return $page->through(static fn (EmployeeSeparation $record): array => SeparationResource::row($record, $today, $open[(int) $record->employee_id] ?? null));
    }

    /**
     * A tab, all pages of it, for the Excel file.
     *
     * @param  Filters  $filters  validated
     * @return Collection<int, EmployeeSeparation>|Collection<int, Employee> people for `unrecorded`
     */
    public function whole(User $reader, string $state, array $filters): Collection
    {
        return $this->listed($reader, $state, $filters)->get();
    }

    /**
     * Of every tab, under the same filters.
     *
     * @param  Filters  $filters  validated
     * @return array<string, int>
     */
    public function counts(User $reader, array $filters): array
    {
        $byStatus = $this->records($reader, $filters)->toBase()->groupBy('status')->selectRaw('status, count(*) as many')->pluck('many', 'status');

        return array_map(
            fn (?SeparationStatus $status): int => $status === null ? $this->unrecorded($reader, $filters)->count() : (int) ($byStatus[$status->value] ?? 0),
            self::STATES,
        );
    }

    /**
     * One tab, in the page's order.
     *
     * @param  Filters  $filters
     * @return Builder<EmployeeSeparation>|Builder<Employee>
     */
    private function listed(User $reader, string $state, array $filters): Builder
    {
        $status = self::STATES[$state];
        if ($status === null) {
            return $this->unrecorded($reader, $filters)
                ->with(['department', 'jobTitle'])->orderBy('first_name')->orderBy('last_name')->orderBy('id');
        }
        $order = $status->isOpen() ? 'asc' : 'desc';

        return $this->records($reader, $filters)->inState($status)
            ->with(['employee.department', 'employee.jobTitle', 'employee.pastPeriods'])
            ->orderBy('last_day', $order)->orderBy('id', $order);
    }

    /**
     * @param  Filters  $filters
     * @return Builder<EmployeeSeparation>
     */
    private function records(User $reader, array $filters): Builder
    {
        return EmployeeSeparation::query()
            ->whereIn('employee_id', $this->people($reader, $filters)->select('id'))
            ->when($filters['reason'] ?? null, static fn (Builder $query, mixed $reason) => $query->where('reason', (int) $reason))
            ->when($filters['from'] ?? null, static fn (Builder $query, string $day) => $query->whereDate('last_day', '>=', $day))
            ->when($filters['to'] ?? null, static fn (Builder $query, string $day) => $query->whereDate('last_day', '<=', $day));
    }

    /**
     * Those with no reason, so none under a filter that asks for one.
     *
     * @param  Filters  $filters
     * @return Builder<Employee>
     */
    private function unrecorded(User $reader, array $filters): Builder
    {
        return $this->people($reader, $filters)->unrecorded()
            ->when($filters['reason'] ?? null, static fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($filters['from'] ?? null, static fn (Builder $query, string $day) => $query->whereDate('termination_date', '>=', $day))
            ->when($filters['to'] ?? null, static fn (Builder $query, string $day) => $query->whereDate('termination_date', '<=', $day));
    }

    /**
     * @param  Filters  $filters
     * @return Builder<Employee>
     */
    private function people(User $reader, array $filters): Builder
    {
        return RequestRowScopes::forUser($reader, EmployeeSeparations::PERMISSION)->applyTo(Employee::query())
            ->matchingPeople(array_intersect_key($filters, ['department_id' => 1, 'search' => 1]))
            ->when($reader->employee_id, static fn (Builder $query, int $own) => $query->whereKeyNot($own));
    }
}
