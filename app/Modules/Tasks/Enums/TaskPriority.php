<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

/**
 * A task's priority (tasks design §5.1, round §ط.1). Display only: it weighs nothing in the count (T13).
 */
enum TaskPriority: int
{
    case Low = 1;
    case Normal = 2;
    case High = 3;
    case Urgent = 4;

    public function label(): string
    {
        return match ($this) {
            self::Low => 'منخفضة',
            self::Normal => 'عادية',
            self::High => 'عالية',
            self::Urgent => 'عاجلة',
        };
    }
}
