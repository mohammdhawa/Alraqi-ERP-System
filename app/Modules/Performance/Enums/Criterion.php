<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/**
 * The eight criteria (evaluation design §5.1). Fixed in code, since each is
 * scored its own way; their weights are data.
 */
enum Criterion: int
{
    case Attendance = 1;
    case Conduct = 2;
    case Tasks = 3;
    case Quality = 4;
    case Competencies = 5;
    case HumanResources = 6;
    case Cooperation = 7;
    case Safety = 8;

    /** As the form numbers it: 01 … 08. */
    public function code(): string
    {
        return sprintf('%02d', $this->value);
    }

    public function label(): string
    {
        return match ($this) {
            self::Attendance => 'الالتزام بالدوام',
            self::Conduct => 'السلوك المهني',
            self::Tasks => 'المهام والإنتاج',
            self::Quality => 'جودة العمل',
            self::Competencies => 'الكفاءات الشخصية',
            self::HumanResources => 'تقييم الموارد البشرية',
            self::Cooperation => 'التعاون',
            self::Safety => 'السلامة',
        };
    }
}
