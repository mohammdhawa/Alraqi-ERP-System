<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** Where an improvement plan stands (evaluation design §11.4). */
enum PlanStatus: int
{
    case Open = 1;
    case Ended = 2;
    case Cancelled = 3;

    public function label(): string
    {
        return match ($this) {
            self::Open      => 'مفتوحة',
            self::Ended     => 'منتهية',
            self::Cancelled => 'ملغاة',
        };
    }
}
