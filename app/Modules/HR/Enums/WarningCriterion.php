<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/**
 * The one evaluation criterion a warning type is evidence for (P9): an
 * attendance warning never counts under conduct, since its days are already
 * counted under attendance.
 */
enum WarningCriterion: int
{
    case Attendance = 1;
    case Conduct = 2;
    case Safety = 3;

    public function label(): string
    {
        return match ($this) {
            self::Attendance => 'الدوام',
            self::Conduct    => 'السلوك',
            self::Safety     => 'السلامة',
        };
    }
}
