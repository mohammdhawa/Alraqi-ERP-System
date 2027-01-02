<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Custody\Resources\HandoverResource;
use App\Modules\Custody\Resources\ItemResource;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\HR\Models\Employee;
use Illuminate\Support\Collection;

/** An item's page, and the section «العهد» on an employee's record (custody design §12). */
class CustodyRecords
{
    /** @return array<string, mixed> */
    public function item(CustodyItem $item, User $reader): array
    {
        $scope = CustodyReach::scope($reader);
        $all = $item->handovers()->with(HandoverResource::LOADS)->orderByDesc('id')->get()->each->setRelation('item', $item);
        $seen = $scope->isUnrestricted() ? $all
            : $all->filter(static fn (CustodyHandover $one): bool => CustodyReach::readsEmployee($reader, $one->employee))->values();
        if ($seen->isEmpty() && ! $scope->isUnrestricted()) {
            throw CustodyException::forbidden('هذا الغرض خارج نطاق صلاحياتك.');
        }

        $others = $seen->count() < $all->count();
        // As in `person()`: what was entered by mistake is not theirs to wonder about.
        $seen = $seen->reject(static fn (CustodyHandover $one): bool => $one->status === HandoverStatus::Cancelled && CustodyReach::isOwn($reader, (int) $one->employee_id))->values();

        $holding = match ($item->state) {
            ItemState::WithEmployee => $all->first(static fn (CustodyHandover $one): bool => $one->status->isOpen()),
            ItemState::Lost         => $all->first(static fn (CustodyHandover $one): bool => $one->status === HandoverStatus::Lost),
            default                 => null,
        };
        $isOwn = CustodyReach::isOwn($reader, $holding?->employee_id);
        $card = ItemResource::card($item);
        if ($isOwn) {
            unset($card['note']);   // never shown to whoever has it
        }
        $render = static fn (CustodyHandover $one): array => HandoverResource::full($one, $reader);
        $current = $seen->first(static fn (CustodyHandover $one): bool => $one->status->isOpen());

        return [
            ...$card,
            'current'   => $current === null ? null : $render($current),
            'handovers' => $seen->map($render)->all(),
            'others'    => $others,   // in other units, whose they do not read (plan K8)
            'can'       => $this->can($item, $all, $reader, CustodyReach::manages($reader) && ! $isOwn),
        ];
    }

    /** @return array<string, mixed> what they have now, and what they had: the newest first */
    public function person(Employee $employee, User $reader): array
    {
        $isOwn = CustodyReach::isOwn($reader, (int) $employee->getKey());
        if (! $isOwn && ! CustodyReach::readsEmployee($reader, $employee)) {
            throw CustodyException::forbidden('عهد هذا الموظف خارج نطاق صلاحياتك.');
        }

        $handovers = CustodyHandover::query()->where('employee_id', $employee->getKey())
            // What was entered by mistake and taken back is not theirs to wonder about.
            ->when($isOwn, static fn ($query) => $query->where('status', '!=', HandoverStatus::Cancelled))
            ->with(['item', ...HandoverResource::LOADS])->orderByDesc('id')->get();
        [$current, $past] = $handovers->partition(static fn (CustodyHandover $one): bool => $one->status->isOpen());
        $render = static fn (Collection $some): array => $some->map(static fn (CustodyHandover $one): array => HandoverResource::full($one, $reader))->values()->all();

        return [
            'current' => $render($current),
            'past'    => $render($past),
            'can'     => ['manage' => CustodyReach::manages($reader) && ! $isOwn],
        ];
    }

    /**
     * @param  Collection<int, CustodyHandover>  $handovers  all of them, newest first
     * @return array<string, bool>
     */
    private function can(CustodyItem $item, Collection $handovers, User $reader, bool $records): array
    {
        $last = $handovers->first(static fn (CustodyHandover $one): bool => $one->status !== HandoverStatus::Cancelled);
        $isOut = $item->state === ItemState::WithEmployee;
        // Damage may be noticed once it is back.
        $reportable = $isOut || ($last?->status === HandoverStatus::Returned && ! CustodyReach::isOwn($reader, (int) $last->employee_id));

        return array_map(static fn (bool $allowed): bool => $records && $allowed, [
            'edit'      => true,
            'hand_over' => $item->state === ItemState::Available,
            'take_back' => $isOut,
            'report'    => $reportable,
            'retire'    => $item->state === ItemState::Available,
            'restore'   => in_array($item->state, [ItemState::Lost, ItemState::Retired], true),
            'delete'    => $handovers->isEmpty(),
        ]);
    }
}
