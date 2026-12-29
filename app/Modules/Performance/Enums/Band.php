<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** What a result is called (evaluation design §9.3), read from the rounded result. */
enum Band: int
{
    case Excellent = 1;
    case VeryGood = 2;
    case Good = 3;
    case Acceptable = 4;
    case Improvement = 5;

    public static function of(float $result): self
    {
        return match (true) {
            $result >= 90 => self::Excellent,
            $result >= 75 => self::VeryGood,
            $result >= 60 => self::Good,
            $result >= 50 => self::Acceptable,
            default       => self::Improvement,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Excellent   => 'ممتاز',
            self::VeryGood    => 'جيد جداً',
            self::Good        => 'جيد',
            self::Acceptable  => 'مقبول',
            self::Improvement => 'خطة تحسين',
        };
    }
}
