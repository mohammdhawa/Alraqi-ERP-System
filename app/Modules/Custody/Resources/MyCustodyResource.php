<?php

declare(strict_types=1);

namespace App\Modules\Custody\Resources;

use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Support\SignedText;
use Illuminate\Support\Collection;

/**
 * What an employee sees of their own custody (custody design §9, §12): in the
 * words they signed, without Finance's notes, the card's value, or a deduction
 * that was never approved.
 */
final class MyCustodyResource
{
    public const LOADS = ['item', 'incidents.deductions'];

    /**
     * @param  Collection<int, CustodyHandover>  $handovers  none cancelled
     * @return array<string, mixed>
     */
    public static function lists(Collection $handovers): array
    {
        $of = static fn (callable $which): array => $handovers->filter($which)->map(self::one(...))->values()->all();

        return [
            'statement' => SignedText::STATEMENT,
            'waiting'   => $of(static fn (CustodyHandover $one): bool => $one->status->isUnsigned()),
            'current'   => $of(static fn (CustodyHandover $one): bool => $one->status === HandoverStatus::Signed),
            'past'      => array_reverse($of(static fn (CustodyHandover $one): bool => ! $one->status->isOpen())),
        ];
    }

    /** @return array<string, mixed> */
    public static function one(CustodyHandover $handover): array
    {
        $text = $handover->signed_text ?? SignedText::of($handover);
        unset($text['statement']);

        return [
            'id'               => (int) $handover->getKey(),
            'version'          => $handover->status === HandoverStatus::Awaiting ? SignedText::version($handover) : null,
            'state'            => $handover->status->toArray(),
            ...$text,
            'signed_at'        => $handover->signed_at?->toIso8601String(),
            'objection'        => $handover->objection,
            'returned_on'      => $handover->returned_on?->toDateString(),
            'return_condition' => $handover->return_condition?->label(),
            'return_defects'   => $handover->return_defects,
            'incidents'        => $handover->incidents->map(static fn (CustodyIncident $incident): array => [
                'kind'        => $incident->kind->label(),
                'happened_on' => $incident->happened_on->toDateString(),
                'details'     => $incident->details,
                'value'       => $incident->value,
                'deduction'   => self::deduction($incident),
            ])->all(),
        ];
    }

    /** @return ?array<string, mixed> the last one that was approved, whatever became of it */
    private static function deduction(CustodyIncident $incident): ?array
    {
        $known = $incident->deductions->last(static fn (CustodyDeduction $one): bool => $one->approved_at !== null);

        return $known === null ? null : [
            'amount'   => $known->amount,
            'state'    => $known->status->toArray(),
            'taken_on' => $known->taken_on?->toDateString(),
        ];
    }
}
