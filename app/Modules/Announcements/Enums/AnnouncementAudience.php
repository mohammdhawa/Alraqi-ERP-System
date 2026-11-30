<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Enums;

/**
 * Who an announcement reaches (D26.2): every account, the managers only, or
 * one unit and every unit under it (§K).
 */
enum AnnouncementAudience: int
{
    case All      = 1;
    case Managers = 2;
    case Unit     = 3;

    public function label(): string
    {
        return match ($this) {
            self::All      => 'الجميع',
            self::Managers => 'المدراء',
            self::Unit     => 'وحدة',
        };
    }
}
