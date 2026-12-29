<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** Where a cycle stands (evaluation design §7). */
enum CycleStatus: int
{
    case Open = 1;
    case Entry = 2;
    case Completed = 3;

    public function label(): string
    {
        return match ($this) {
            self::Open      => 'مفتوحة',
            self::Entry     => 'إدخال التقييمات',
            self::Completed => 'مكتملة',
        };
    }
}
