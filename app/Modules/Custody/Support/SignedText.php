<?php

declare(strict_types=1);

namespace App\Modules\Custody\Support;

use App\Modules\Custody\Models\CustodyHandover;

/** What someone signs for, as it reads at that moment (custody design §5.2). */
final class SignedText
{
    public const STATEMENT = 'استلمت ما يلي، وهو في عهدتي حتى أعيده.';

    /** @return array{statement: string, type: string, name: string, number: ?string, condition: string, defects: ?string, extras: ?string, handed_on: ?string} */
    public static function of(CustodyHandover $handover): array
    {
        $item = $handover->item;

        return [
            'statement' => self::STATEMENT,
            'type'      => $item->type->label(),
            'name'      => $item->name,
            'number'    => $item->number,
            'condition' => $handover->condition->label(),
            'defects'   => $handover->defects,
            'extras'    => $handover->extras,
            'handed_on' => $handover->handed_on?->toDateString(),   // null is «قبل النظام»
        ];
    }

    /** What a client sends back to say which words were on the screen (plan K4). */
    public static function version(CustodyHandover $handover): string
    {
        return sha1((string) json_encode(self::of($handover), JSON_UNESCAPED_UNICODE));
    }
}
