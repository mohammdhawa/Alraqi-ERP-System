<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** Where a review request stands (evaluation design §11.3). */
enum ReviewState: int
{
    case Deciding = 1;
    case Confirming = 2;
    case Closed = 3;

    public function label(): string
    {
        return match ($this) {
            self::Deciding   => 'بانتظار قرار المدير الأعلى',
            self::Confirming => 'بانتظار تأكيد مدير الموارد البشرية',
            self::Closed     => 'مغلق',
        };
    }
}
