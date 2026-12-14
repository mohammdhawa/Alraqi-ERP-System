<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

/** How often a series recurs (tasks design §8, T15): weekly or monthly, never daily. */
enum TaskFrequency: int
{
    case Weekly = 1;
    case Monthly = 2;

    public function label(): string
    {
        return match ($this) {
            self::Weekly => 'أسبوعية',
            self::Monthly => 'شهرية',
        };
    }
}
