<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** What an evaluation's history records. */
enum PerformanceEventType: int
{
    case PartSubmitted = 1;

    public function label(): string
    {
        return match ($this) {
            self::PartSubmitted => 'رفع جزء من التقييم',
        };
    }
}
