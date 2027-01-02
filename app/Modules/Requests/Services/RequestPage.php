<?php

declare(strict_types=1);

namespace App\Modules\Requests\Services;

use App\Modules\Approvals\Support\ApprovalRelations;
use App\Modules\Approvals\Support\WithHrManager;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Requests\Support\RequestReach;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The page of administrative requests, over the units the reader covers, and
 * the list of one person's own (administrative requests design §9, §10).
 *
 * @phpstan-type Filters array{type_id?: int|string|null, department_id?: int|string|null, search?: ?string}
 */
class RequestPage
{
    /** The page's tabs, as a client names them. */
    public const STATES = [
        'pending'   => RequestStatus::Pending,
        'approved'  => RequestStatus::Approved,
        'rejected'  => RequestStatus::Rejected,
        'withdrawn' => RequestStatus::Withdrawn,
    ];

    /**
     * The waiting ones oldest first: they are what there is to do.
     *
     * @param  Filters  $filters  validated
     * @return LengthAwarePaginator<int, AdministrativeRequest>
     */
    public function rows(User $reader, RequestStatus $status, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->records($reader, $filters)->inState($status)
            ->with(['employee', 'type', 'approval.steps.approver'])
            ->orderBy('id', $status === RequestStatus::Pending ? 'asc' : 'desc')
            ->paginate($perPage);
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

        return array_map(static fn (RequestStatus $status): int => (int) ($byStatus[$status->value] ?? 0), self::STATES);
    }

    /** @return list<array{id: int, name: string}> what the page may be narrowed to: a deleted one while any request has it */
    public function types(): array
    {
        return RequestTypes::ordered(
            AdministrativeRequestType::withTrashed()->where(static fn (Builder $type) => $type->whereNull('deleted_at')->orWhereHas('requests'))->get(),
        )->map(static fn (AdministrativeRequestType $type): array => ['id' => $type->id, 'name' => $type->name])->all();
    }

    /** @return LengthAwarePaginator<int, AdministrativeRequest> */
    public function own(Employee $employee, ?RequestStatus $status, int $perPage): LengthAwarePaginator
    {
        return AdministrativeRequest::query()->whereBelongsTo($employee)
            ->when($status, static fn (Builder $query, RequestStatus $one) => $query->where('status', $one))
            ->with(self::whole())->orderByDesc('id')->paginate($perPage);
    }

    /** @return array<int|string, mixed> what one request in full reads */
    public static function whole(): array
    {
        return ['employee', 'type', 'attachments', 'approval' => static fn ($approval) => $approval->with(ApprovalRelations::liveState())];
    }

    /**
     * @param  Filters  $filters
     * @return Builder<AdministrativeRequest>
     */
    private function records(User $reader, array $filters): Builder
    {
        $people = RequestRowScopes::forUser($reader, RequestReach::VIEW)->applyTo(Employee::withTrashed())
            ->matchingPeople(array_intersect_key($filters, ['department_id' => 1, 'search' => 1]));

        return AdministrativeRequest::query()->whereIn('employee_id', $people->select('id'))
            ->when($filters['type_id'] ?? null, static fn (Builder $query, mixed $type) => $query->where('type_id', (int) $type))
            ->when(filter_var($filters['with_hr'] ?? false, FILTER_VALIDATE_BOOLEAN), static fn (Builder $query) => $query->whereHas('approval', WithHrManager::apply(...)));
    }
}
