<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/** Where a paper an employee sent stands (employee file design §5). */
enum PaperUploadStatus: int
{
    case Waiting = 1;
    case Accepted = 2;
    case Rejected = 3;
    case Withdrawn = 4;

    public function label(): string
    {
        return match ($this) {
            self::Waiting   => 'بانتظار المراجعة',
            self::Accepted  => 'مقبولة',
            self::Rejected  => 'مرفوضة',
            self::Withdrawn => 'مسحوبة',
        };
    }
}
