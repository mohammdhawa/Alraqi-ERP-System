<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

/**
 * An extension request's state (tasks design §5.3). Withdrawn: the task was cancelled while it was pending.
 */
enum ExtensionStatus: int
{
    case Pending = 1;
    case Approved = 2;
    case Rejected = 3;
    case Withdrawn = 4;

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'بانتظار القرار',
            self::Approved => 'موافق عليه',
            self::Rejected => 'مرفوض',
            self::Withdrawn => 'مسحوب',
        };
    }
}
