<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/** Where a person stands with their contract (contracts design §5): worked out when read, never stored. */
enum ContractState: string
{
    case Active   = 'active';
    case Ending   = 'ending';
    case Ended    = 'ended';
    case Upcoming = 'upcoming';
    case Missing  = 'missing';

    public function label(): string
    {
        return match ($this) {
            self::Active   => 'سارٍ',
            self::Ending   => 'ينتهي قريباً',
            self::Ended    => 'عقده منتهٍ',
            self::Upcoming => 'لم يبدأ بعد',
            self::Missing  => 'بلا عقد',
        };
    }

    /** @return array{value: string, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
