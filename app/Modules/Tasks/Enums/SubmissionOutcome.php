<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

/**
 * How the reviewer decided a submission (tasks design §5.2). A pending submission has no outcome (null).
 */
enum SubmissionOutcome: int
{
    case Accepted = 1;
    case Returned = 2;

    public function label(): string
    {
        return match ($this) {
            self::Accepted => 'مقبول',
            self::Returned => 'مُعاد',
        };
    }
}
