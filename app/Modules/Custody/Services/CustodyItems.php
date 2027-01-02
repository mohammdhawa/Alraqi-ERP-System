<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Custody\Support\CustodyReach;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The cards (custody design §4). Every act locks the item's row first, as the
 * handovers do: what an item's state is, is decided there and nowhere else.
 */
class CustodyItems
{
    public function __construct(private readonly CustodyNotifier $notifier) {}

    /** @param  array<string, mixed>  $fields  validated: type, name, number, value, note */
    public function add(array $fields, User $by): CustodyItem
    {
        return $this->numbered($fields, static fn (array $fields): CustodyItem => CustodyItem::create([
            ...$fields,
            'state'      => ItemState::Available,
            'created_by' => $by->getKey(),
        ]));
    }

    /**
     * What is unsigned is corrected with its card: an objection is often to the
     * card itself (plan K2). What was signed stays as it read.
     *
     * @param  array<string, mixed>  $changes  validated, only what was sent
     */
    public function edit(CustodyItem $item, array $changes, User $by): void
    {
        DB::transaction(function () use ($item, $changes, $by): void {
            $locked = $this->lockOne($item);
            $handover = $locked->holding();
            CustodyReach::refuseOwn($by, $handover?->employee_id);

            $this->numbered($changes, static fn (array $changes) => $locked->update($changes), $locked);

            if ($locked->wasChanged(['type', 'name', 'number']) && $handover?->status->isUnsigned() === true) {
                $handover->askAgain();
                $this->notifier->corrected($handover);
            }
        });
    }

    public function retire(CustodyItem $item, string $reason, User $by): void
    {
        DB::transaction(function () use ($item, $reason): void {
            $locked = $this->lockOne($item);
            if ($locked->state !== ItemState::Available) {
                throw CustodyException::conflict(self::taken($locked));
            }
            $locked->update(['state' => ItemState::Retired, 'retire_reason' => $reason]);
        });
    }

    /** Back in use, or found. */
    public function restore(CustodyItem $item, User $by): void
    {
        DB::transaction(function () use ($item, $by): void {
            $locked = $this->lockOne($item);
            if ($locked->state !== ItemState::Lost && $locked->state !== ItemState::Retired) {
                throw CustodyException::conflict('هذا الغرض ليس مفقوداً ولا خارج الاستعمال.');
            }
            CustodyReach::refuseOwn($by, $locked->holding()?->employee_id);
            $locked->update(['state' => ItemState::Available, 'retire_reason' => null]);
        });
    }

    /** Only one never handed to anyone: otherwise its history would go with it. */
    public function delete(CustodyItem $item): void
    {
        DB::transaction(function () use ($item): void {
            $locked = $this->lockOne($item);
            if ($locked->handovers()->exists()) {
                throw CustodyException::conflict('سُلّم هذا الغرض من قبل، فلا يُحذف. أخرجه من الاستعمال.');
            }
            $locked->delete();
        });
    }

    /**
     * In one order, so that two acts over the same items wait for each other.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, CustodyItem> by id
     */
    public function lock(array $ids): Collection
    {
        return CustodyItem::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    public function lockOne(CustodyItem $item): CustodyItem
    {
        return CustodyItem::query()->lockForUpdate()->findOrFail($item->getKey());
    }

    /** Why it cannot be handed over or retired now. */
    public static function taken(CustodyItem $item): string
    {
        return match ($item->state) {
            ItemState::WithEmployee => "هذا الغرض مع {$item->current?->employee->full_name}. سجّل إعادته أولاً.",
            ItemState::Lost         => 'هذا الغرض مسجّل مفقوداً.',
            ItemState::Retired      => 'هذا الغرض خارج الاستعمال أصلاً.',
            ItemState::Available    => 'هذا الغرض متاح.',
        };
    }

    /** Without spaces and in capitals, so that one number typed twice is one item. */
    public static function normal(?string $number): ?string
    {
        $number = mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $number));

        return $number === '' ? null : $number;
    }

    /**
     * Writes a card whose number no other of its type has. The index settles
     * two written at once.
     *
     * @template T
     *
     * @param  array<string, mixed>  $fields
     * @param  callable(array<string, mixed>): T  $write
     * @return T
     */
    private function numbered(array $fields, callable $write, ?CustodyItem $item = null): mixed
    {
        if (array_key_exists('number', $fields)) {
            $fields['number'] = self::normal($fields['number']);
        }
        $number = array_key_exists('number', $fields) ? $fields['number'] : $item?->number;
        $type = $fields['type'] ?? $item?->type;

        $refuse = static function () use ($number, $type, $item): void {
            $other = $number === null ? null : CustodyItem::query()->where('type', $type)->where('number', $number)
                ->when($item, static fn ($query) => $query->whereKeyNot($item->getKey()))->first();
            if ($other !== null) {
                throw CustodyException::conflict("هذا الرقم مسجّل لـ«{$other->name}».");
            }
        };
        $refuse();

        try {
            return $write($fields);
        } catch (UniqueConstraintViolationException) {
            $refuse();

            throw CustodyException::conflict('هذا الرقم مسجّل لغرض آخر.');
        }
    }
}
