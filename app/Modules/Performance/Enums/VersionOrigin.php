<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** What made an approved version of an evaluation (evaluation design §11.6). */
enum VersionOrigin: int
{
    case Approval = 1;
    case Review = 2;
    case Reopening = 3;

    public function label(): string
    {
        return match ($this) {
            self::Approval  => 'اعتماد المدير العام',
            self::Review    => 'طلب مراجعة',
            self::Reopening => 'إعادة فتح',
        };
    }
}
