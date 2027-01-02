<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemCondition;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Handing items over, what Finance puts right before they are signed for, and
 * taking them back (custody design §5, §6). The person first, then the items by id: the order
 * everything here locks in.
 */
class CustodyHandovers
{
    public const OVER = 'لم تعد هذه العهدة مفتوحة.';

    public function __construct(
        private readonly CustodyItems $items,
        private readonly CustodyNotifier $notifier,
    ) {}

    /**
     * All of them or none.
     *
     * @param  ?string  $day  null for «قبل النظام»
     * @param  array<int, array<string, mixed>>  $lines  validated: `item_id` or a new `item`, `condition`, `defects`, `extras`
     * @return Collection<int, CustodyHandover>
     */
    public function handOver(Employee $to, ?string $day, array $lines, User $by): Collection
    {
        CustodyReach::refuseOwn($by, (int) $to->getKey());

        return DB::transaction(function () use ($to, $day, $lines, $by): Collection {
            $employee = Employee::query()->lockForUpdate()->findOrFail($to->getKey());
            if ($employee->status !== EmployeeStatus::Active) {
                throw CustodyException::refused('هذا الموظف ليس على رأس عمله.');
            }
            // Every lock before any plain read, which would fix what the rest sees.
            $items = $this->items->lock(array_map(intval(...), array_filter(array_column($lines, 'item_id'))));
            $this->checkHired($employee, $day);

            $handovers = collect($lines)->map(function (array $line) use ($items, $employee, $day, $by): CustodyHandover {
                $item = isset($line['item_id']) ? $items[(int) $line['item_id']] : $this->items->add($line['item'], $by);
                self::refuseUnavailable($item);
                $this->checkFree($item, $day);

                $condition = ItemCondition::from((int) $line['condition']);
                $handover = CustodyHandover::create([
                    'item_id'     => $item->getKey(),
                    'employee_id' => $employee->getKey(),
                    'handed_on'   => $day,
                    'condition'   => $condition,
                    'defects'     => $condition->needsWords() ? $line['defects'] : null,
                    'extras'      => $line['extras'] ?? null,
                    'status'      => HandoverStatus::Awaiting,
                    'asked_at'    => now(),
                    'recorded_by' => $by->getKey(),
                ]);
                $item->update(['state' => ItemState::WithEmployee]);

                return $handover->setRelation('item', $item)->setRelation('employee', $employee);
            });
            $this->notifier->handed($handovers);

            return $handovers;
        });
    }

    /**
     * The day, the condition and what comes with it, until it is signed: the
     * wrong person or the wrong item is cancelled (plan K3). It asks for the
     * signature again.
     *
     * @param  array<string, mixed>  $changes  validated, only what was sent; `handed_on` null for «قبل النظام»
     */
    public function correct(CustodyHandover $handover, array $changes, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $handover->employee_id);

        DB::transaction(function () use ($handover, $changes): void {
            [$item, $locked] = $this->locked($handover);
            self::refuseUnlessUnsigned($locked, 'وقّعها الموظف، فلا تُعدَّل.');

            if (array_key_exists('handed_on', $changes)) {
                $this->checkHired($locked->employee, $changes['handed_on']);
                $this->checkFree($item, $changes['handed_on']);
                self::refuseAfterIncident($locked, $changes['handed_on']);
            }
            $condition = isset($changes['condition']) ? ItemCondition::from((int) $changes['condition']) : $locked->condition;
            $changes['condition'] = $condition;
            $changes['defects'] = self::words($condition, $changes['defects'] ?? $locked->defects, 'defects');

            $locked->askAgain($changes);
            $this->notifier->corrected($locked);
        });
    }

    /** Entered by mistake. */
    public function cancel(CustodyHandover $handover, string $reason, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $handover->employee_id);

        DB::transaction(function () use ($handover, $reason, $by): void {
            [$item, $locked] = $this->locked($handover);
            self::refuseUnlessUnsigned($locked, 'وقّعها الموظف، فلا تُلغى. سجّل إعادتها.');

            $locked->update(['status' => HandoverStatus::Cancelled, 'cancel_reason' => $reason, 'cancelled_by' => $by->getKey()]);
            $item->update(['state' => ItemState::Available]);
        });
    }

    /**
     * Whoever has it, signed for or not, suspended or gone: it did come back.
     *
     * @param  array<string, mixed>  $fields  validated: `returned_on`, `condition`, `defects`, `note`, `retire`
     */
    public function takeBack(CustodyHandover $handover, array $fields, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $handover->employee_id);

        DB::transaction(function () use ($handover, $fields, $by): void {
            [$item, $locked] = $this->locked($handover);
            if (! $locked->status->isOpen()) {
                throw CustodyException::conflict(self::OVER);
            }
            self::refuseBefore($locked, $fields['returned_on'], 'returned_on');

            $condition = ItemCondition::from((int) $fields['condition']);
            $locked->update([
                'status'           => HandoverStatus::Returned,
                'returned_on'      => $fields['returned_on'],
                'return_condition' => $condition,
                'return_defects'   => self::words($condition, $fields['defects'] ?? null, 'defects'),
                'return_note'      => $fields['note'] ?? null,
                'returned_by'      => $by->getKey(),
            ]);
            $item->update(($fields['retire'] ?? false)
                ? ['state' => ItemState::Retired, 'retire_reason' => "أُعيد: {$condition->label()}"]
                : ['state' => ItemState::Available]);
            $this->notifier->returned($locked);
        });
    }

    /**
     * Until the item is someone's again; one recorded by mistake is put right
     * by handing the item over anew.
     *
     * @param  array<string, mixed>  $changes  validated, only what was sent: `condition`, `defects`, `note`
     */
    public function correctReturn(CustodyHandover $handover, array $changes, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $handover->employee_id);

        DB::transaction(function () use ($handover, $changes): void {
            [$item, $locked] = $this->locked($handover);
            if ($locked->status !== HandoverStatus::Returned) {
                throw CustodyException::conflict('لم تُسجَّل إعادة هذه العهدة.');
            }
            if ($item->handovers()->where('id', '>', $locked->getKey())->where('status', '!=', HandoverStatus::Cancelled)->exists()) {
                throw CustodyException::conflict('سُلّم الغرض من جديد، فلا تُعدَّل إعادته.');
            }

            $condition = isset($changes['condition']) ? ItemCondition::from((int) $changes['condition']) : $locked->return_condition;
            $locked->update([
                'return_condition' => $condition,
                'return_defects'   => self::words($condition, $changes['defects'] ?? $locked->return_defects, 'defects'),
                'return_note'      => array_key_exists('note', $changes) ? $changes['note'] : $locked->return_note,
            ]);
            if ($locked->wasChanged(['return_condition', 'return_defects'])) {
                $this->notifier->returnCorrected($locked);
            }
        });
    }

    /**
     * The handover as it stands once its item is locked.
     *
     * @return array{0: CustodyItem, 1: CustodyHandover}
     */
    public function locked(CustodyHandover $handover): array
    {
        $item = CustodyItem::query()->lockForUpdate()->findOrFail($handover->item_id);
        // Locked too, and so read as it is now rather than as the transaction first saw it.
        $locked = CustodyHandover::query()->lockForUpdate()->findOrFail($handover->getKey());

        return [$item, $locked->setRelation('item', $item)];
    }

    /** What is wrong with it, which has to be said where there is something; null where there is not. */
    public static function words(ItemCondition $condition, ?string $words, string $field): ?string
    {
        if (! $condition->needsWords()) {
            return null;
        }
        if (blank($words)) {
            throw ValidationException::withMessages([$field => 'صف العيوب أو التلف.']);
        }

        return $words;
    }

    /** Nothing happens to an item in someone's hands before it was in them. */
    public static function refuseBefore(CustodyHandover $handover, string $day, string $field): void
    {
        $from = $handover->handed_on?->toDateString();
        if ($from !== null && $day < $from) {
            throw ValidationException::withMessages([$field => "اليوم قبل يوم التسليم ({$from})."]);
        }
    }

    private static function refuseAfterIncident(CustodyHandover $handover, ?string $day): void
    {
        $happened = $handover->incidents()->min('happened_on');
        if ($day !== null && $happened !== null && $day > ($first = substr((string) $happened, 0, 10))) {
            throw ValidationException::withMessages(['handed_on' => "سُجّل تلفه في {$first}، فلا يكون التسليم بعده."]);
        }
    }

    private static function refuseUnlessUnsigned(CustodyHandover $handover, string $signed): void
    {
        if (! $handover->status->isUnsigned()) {
            throw CustodyException::conflict($handover->status === HandoverStatus::Signed ? $signed : self::OVER);
        }
    }

    private static function refuseUnavailable(CustodyItem $item): void
    {
        if ($item->state === ItemState::WithEmployee) {
            throw CustodyException::conflict("«{$item->name}» مع {$item->current?->employee->full_name}. سجّل إعادته أولاً.");
        }
        if ($item->state !== ItemState::Available) {
            throw CustodyException::conflict("«{$item->name}» غير متاح.");
        }
    }

    /** Not before they first worked here: they may have left and come back since. */
    private function checkHired(Employee $employee, ?string $day): void
    {
        $began = collect([$employee->hire_date, ...$employee->separations()->pluck('starts_on')])
            ->filter()->map(static fn ($date): string => $date->toDateString())->min();

        if ($day !== null && $began !== null && $day < $began) {
            throw ValidationException::withMessages(['handed_on' => "يوم التسليم قبل تاريخ التعيين ({$began})."]);
        }
    }

    /** Nobody is given what someone else still had that day. */
    private function checkFree(CustodyItem $item, ?string $day): void
    {
        $free = collect([
            $item->handovers()->max('returned_on'),
            CustodyIncident::query()->where('kind', IncidentKind::Lost)->whereIn('handover_id', $item->handovers()->select('id'))->max('happened_on'),
        ])->filter()->map(static fn (string $date): string => substr($date, 0, 10))->max();

        if ($free !== null && ($day === null || $day < $free)) {
            throw ValidationException::withMessages(['handed_on' => "«{$item->name}» كان مع غيره حتى {$free}، فلا يُسلَّم قبله."]);
        }
    }
}
