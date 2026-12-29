<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** Where one evaluation stands on its route (evaluation design §9.4). */
enum EvaluationStatus: int
{
    case Entry = 1;
    case Review = 2;
    case Verification = 3;
    case Approval = 4;
    case Published = 5;
    case NotIssued = 6;

    /** Published or not issued: on no step of the route. */
    public function isOver(): bool
    {
        return $this === self::Published || $this === self::NotIssued;
    }

    public function label(): string
    {
        return match ($this) {
            self::Entry        => 'إدخال الدرجات',
            self::Review       => 'مراجعة المدير الأعلى',
            self::Verification => 'تحقق الموارد البشرية',
            self::Approval     => 'اعتماد المدير العام',
            self::Published    => 'منشور',
            self::NotIssued    => 'لم يصدر تقييم',
        };
    }
}
