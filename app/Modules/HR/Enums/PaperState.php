<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/** Where an employee stands with a paper HR requires (employee file design §6); worked out when read, never stored. */
enum PaperState: string
{
    case Present = 'present';
    case Waiting = 'waiting';
    case Expired = 'expired';
    case Missing = 'missing';

    public function label(): string
    {
        return match ($this) {
            self::Present => 'موجودة',
            self::Waiting => 'قيد المراجعة',
            self::Expired => 'منتهية',
            self::Missing => 'ناقصة',
        };
    }

    /** @return array{value: string, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
