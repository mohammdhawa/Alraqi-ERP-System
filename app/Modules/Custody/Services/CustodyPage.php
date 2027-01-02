<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\CustodyTab;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Custody\Resources\IncidentResource;
use App\Modules\Custody\Resources\ItemResource;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\Custody\Support\PersonSearch;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Shared\Support\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The custody page (its design §12): the items by where they are, and what is
 * not settled yet of what was lost or damaged. Whoever reads some units sees
 * what is with their people, or was lost with them. The reader's own losses
 * are never under «حسومات»: they are not theirs to settle.
 *
 * @phpstan-type Filters array{type?: int|string|null, department_id?: int|string|null, search?: ?string}
 */
class CustodyPage
{
    /**
     * @param  Filters  $filters  validated
     * @return LengthAwarePaginator<int, array<string, mixed>> the rows, rendered
     */
    public function rows(User $reader, CustodyTab $tab, array $filters, int $perPage): LengthAwarePaginator
    {
        $this->ensureReads($reader, $tab);

        return $tab === CustodyTab::Deductions
            ? $this->unsettled($reader, $filters)->paginate($perPage)->through(IncidentResource::row(...))
            : $this->items($reader, $tab, $filters)->paginate($perPage)->through(ItemResource::row(...));
    }

    /**
     * A tab, all pages of it, for the Excel file.
     *
     * @param  Filters  $filters  validated
     * @return Collection<int, CustodyItem>|Collection<int, CustodyIncident> what happened, for `deductions`
     */
    public function whole(User $reader, CustodyTab $tab, array $filters): Collection
    {
        $this->ensureReads($reader, $tab);

        return ($tab === CustodyTab::Deductions ? $this->unsettled($reader, $filters) : $this->items($reader, $tab, $filters))->get();
    }

    /**
     * Of every tab they may open, under the same filters.
     *
     * @param  Filters  $filters  validated
     * @return array<string, int>
     */
    public function counts(User $reader, array $filters): array
    {
        $counts = [];
        foreach (CustodyTab::cases() as $tab) {
            if (self::opens($reader, $tab)) {
                $counts[$tab->value] = ($tab === CustodyTab::Deductions ? $this->unsettled($reader, $filters) : $this->items($reader, $tab, $filters))->count();
            }
        }

        return $counts;
    }

    private static function opens(User $reader, CustodyTab $tab): bool
    {
        return ! $tab->isNobodys() || CustodyReach::scope($reader)->isUnrestricted();
    }

    private function ensureReads(User $reader, CustodyTab $tab): void
    {
        if (! self::opens($reader, $tab)) {
            throw CustodyException::forbidden('هذا التبويب لمن يرى عهد الشركة كلها.');
        }
    }

    /**
     * @param  Filters  $filters
     * @return Builder<CustodyItem>
     */
    private function items(User $reader, CustodyTab $tab, array $filters): Builder
    {
        $query = CustodyItem::query()->inState($tab->itemState());
        $this->matching($query, $filters['type'] ?? null);

        if ($tab->isNobodys()) {
            return $query
                ->when($filters['department_id'] ?? null, static fn (Builder $none) => $none->whereRaw('1 = 0'))   // in nobody's hands, in no unit
                ->when($filters['search'] ?? null, static fn (Builder $items, string $typed) => $items->where(static fn (Builder $any) => self::named($any, $typed)))
                ->orderByDesc('id');
        }

        $with = $tab === CustodyTab::Lost ? 'lastLoss' : 'current';
        $typed = $filters['search'] ?? null;

        return $query
            ->whereHas($with, function (Builder $handover) use ($reader, $tab, $filters): void {
                if ($tab === CustodyTab::Unsigned) {
                    $handover->whereIn($handover->qualifyColumn('status'), HandoverStatus::unsigned());
                }
                $this->inReach($handover, $reader, $filters['department_id'] ?? null, $tab === CustodyTab::Left);
            })
            ->when($typed, static fn (Builder $items) => $items->where(static fn (Builder $any) => self::named($any, $typed)
                ->orWhereHas($with, static fn (Builder $handover) => self::held($handover, $typed))))
            ->with("{$with}.employee.department")
            ->orderByDesc(CustodyHandover::query()->selectRaw('max(id)')->whereColumn('item_id', 'custody_items.id'))
            ->orderByDesc('id');
    }

    /**
     * What is undecided, waiting for المدير العام, or approved and not taken:
     * all but «بلا حسم», which proposing takes back, and what was taken.
     *
     * @param  Filters  $filters
     * @return Builder<CustodyIncident>
     */
    private function unsettled(User $reader, array $filters): Builder
    {
        $typed = $filters['search'] ?? null;

        return CustodyIncident::query()
            ->whereNull('no_deduction_reason')
            ->whereDoesntHave('deductions', static fn (Builder $one) => $one->where('status', DeductionStatus::Taken))
            ->whereHas('handover', function (Builder $handover) use ($reader, $filters, $typed): void {
                $this->inReach($handover, $reader, $filters['department_id'] ?? null);
                $handover->where('status', '!=', HandoverStatus::Cancelled)   // entered by mistake, and what was recorded under it with it
                    ->when($reader->employee_id, static fn (Builder $query, int $own) => $query->where('employee_id', '!=', $own))
                    ->whereHas('item', fn (Builder $item) => $this->matching($item, $filters['type'] ?? null))
                    ->when($typed, static fn (Builder $query) => $query->where(static fn (Builder $any) => self::held($any, $typed)
                        ->orWhereHas('item', static fn (Builder $item) => $item->where(static fn (Builder $name) => self::named($name, $typed)))));
            })
            ->with(['handover.item', 'handover.employee.department', 'liveDeduction'])
            ->orderByDesc('happened_on')->orderByDesc('id');
    }

    /**
     * @param  Builder<CustodyHandover>  $handover
     */
    private function inReach(Builder $handover, User $reader, int|string|null $unitId, bool $left = false): void
    {
        $scope = CustodyReach::scope($reader);
        if ($scope->isUnrestricted() && $unitId === null && ! $left) {
            return;
        }

        $people = $scope->applyTo(Employee::withTrashed())
            ->matchingPeople($unitId === null ? [] : ['department_id' => (int) $unitId])
            ->when($left, static fn (Builder $query) => $query->where('status', EmployeeStatus::Terminated));
        $handover->whereIn($handover->qualifyColumn('employee_id'), $people->select('id'));
    }

    /** @param  Builder<CustodyItem>  $query */
    private function matching(Builder $query, int|string|null $type): void
    {
        $query->when($type, static fn (Builder $items, int|string $type) => $items->where('type', (int) $type));
    }

    /**
     * @param  Builder<CustodyItem>  $any  a group of alternatives
     * @return Builder<CustodyItem>
     */
    private static function named(Builder $any, string $typed): Builder
    {
        SearchTerm::orWhere($any, $any->qualifyColumn('name'), trim($typed));
        if (($number = CustodyItems::normal($typed)) !== null) {
            SearchTerm::orWhere($any, $any->qualifyColumn('number'), $number);
        }

        return $any;
    }

    /**
     * @param  Builder<CustodyHandover>  $handover
     * @return Builder<CustodyHandover>
     */
    private static function held(Builder $handover, string $typed): Builder
    {
        return $handover->whereIn($handover->qualifyColumn('employee_id'), PersonSearch::apply(Employee::withTrashed(), $typed)->select('id'));
    }
}
