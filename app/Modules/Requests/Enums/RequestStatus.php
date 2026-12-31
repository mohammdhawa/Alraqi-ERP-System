<?php

declare(strict_types=1);

namespace App\Modules\Requests\Enums;

/** Where an administrative request stands (its design §11). */
enum RequestStatus: int
{
    case Pending   = 1;
    case Approved  = 2;
    case Rejected  = 3;
    case Withdrawn = 4;   // by whoever sent it, or closed with their service

    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'قيد الاعتماد',
            self::Approved  => 'معتمد',
            self::Rejected  => 'مرفوض',
            self::Withdrawn => 'مسحوب',
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
