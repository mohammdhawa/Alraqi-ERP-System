<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** Why someone in a cycle gets no evaluation (evaluation design §7.1). The last is found at scoring. */
enum NotIssuedReason: int
{
    case Suspended = 1;
    case NoManager = 2;
    case NotEnoughDays = 3;
    case NotEnoughCriteria = 4;

    public function label(): string
    {
        return match ($this) {
            self::Suspended         => 'موقوف عن العمل',
            self::NoManager         => 'لا مدير له في الهيكل',
            self::NotEnoughDays     => 'أيام العمل أقل من الحد الأدنى',
            self::NotEnoughCriteria => 'المعايير المُقيَّمة أقل من الحد الأدنى',
        };
    }
}
