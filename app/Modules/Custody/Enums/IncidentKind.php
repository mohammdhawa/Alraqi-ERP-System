<?php

declare(strict_types=1);

namespace App\Modules\Custody\Enums;

/** What happened to an item (custody design §7). A loss ends its handover; damage does not. */
enum IncidentKind: int
{
    case Lost    = 1;
    case Damaged = 2;

    public function label(): string
    {
        return match ($this) {
            self::Lost    => 'فُقدت',
            self::Damaged => 'تلفت',
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
