<?php

declare(strict_types=1);

namespace App\Modules\Custody\Resources;

use App\Modules\Custody\Models\CustodyItem;

/** An item's card (custody design §4). */
final class ItemResource
{
    /** @return array<string, mixed> what names it, wherever it appears */
    public static function stub(CustodyItem $item): array
    {
        return [
            'id'     => (int) $item->getKey(),
            'type'   => $item->type->toArray(),
            'name'   => $item->name,
            'number' => $item->number,
        ];
    }

    /** @return array<string, mixed> */
    public static function card(CustodyItem $item): array
    {
        return [
            ...self::stub($item),
            'value'         => $item->value,
            'note'          => $item->note,
            'state'         => $item->state->toArray(),
            'retire_reason' => $item->retire_reason,
        ];
    }

    /** @return array<string, mixed> a line of the page, with whoever has it or lost it */
    public static function row(CustodyItem $item): array
    {
        $handover = $item->holding();

        return [
            ...self::stub($item),
            'value'    => $item->value,
            'state'    => $item->state->toArray(),
            'holder'   => $handover === null ? null : HandoverResource::person($handover->employee),
            'handover' => $handover === null ? null : [
                'id'        => (int) $handover->getKey(),
                'status'    => $handover->status->toArray(),
                'handed_on' => $handover->handed_on?->toDateString(),
                'signed_at' => $handover->signed_at?->toIso8601String(),
                'objection' => $handover->objection,
            ],
        ];
    }
}
