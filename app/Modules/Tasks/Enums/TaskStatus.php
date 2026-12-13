<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

/**
 * A task's state (tasks design §6, T1). Done is final; a cancelled task is out of every count.
 */
enum TaskStatus: int
{
    case New = 1;
    case InProgress = 2;
    case Submitted = 3;
    case Done = 4;
    case Cancelled = 5;

    public function label(): string
    {
        return match ($this) {
            self::New => 'جديدة',
            self::InProgress => 'قيد التنفيذ',
            self::Submitted => 'بانتظار المراجعة',
            self::Done => 'منجزة',
            self::Cancelled => 'ملغاة',
        };
    }

    /** Not done and not cancelled: still being worked or reviewed. */
    public function isOpen(): bool
    {
        return in_array($this, [self::New, self::InProgress, self::Submitted], true);
    }
}
