<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** What happened to an evaluation, in its own history (evaluation design §12). */
enum PerformanceEventType: int
{
    case PartSubmitted = 1;
    case Reviewed = 2;
    case ReviewPassedOn = 3;
    case Verified = 4;
    case StepSkipped = 5;
    case Returned = 6;
    case Approved = 7;
    case NotIssued = 8;
    case Acknowledged = 9;
    case ReviewRequested = 10;
    case ReviewDecided = 11;
    case ReviewSentBack = 12;
    case ReviewConfirmed = 13;
    case Reopened = 14;
    case ReopeningEnded = 15;

    public function label(): string
    {
        return match ($this) {
            self::PartSubmitted   => 'رفع جزء من التقييم',
            self::Reviewed        => 'مراجعة المدير الأعلى',
            self::ReviewPassedOn  => 'تمرير مراجعة متأخرة',
            self::Verified        => 'تحقق الموارد البشرية',
            self::StepSkipped     => 'خطوة لا تنطبق',
            self::Returned        => 'إعادة التقييم',
            self::Approved        => 'اعتماد المدير العام',
            self::NotIssued       => 'لم يصدر تقييم',
            self::Acknowledged    => 'اطّلاع الموظف',
            self::ReviewRequested => 'طلب مراجعة',
            self::ReviewDecided   => 'قرار في طلب المراجعة',
            self::ReviewSentBack  => 'إعادة طلب المراجعة',
            self::ReviewConfirmed => 'إغلاق طلب المراجعة',
            self::Reopened        => 'إعادة فتح التقييم',
            self::ReopeningEnded  => 'انتهت إعادة الفتح وبقيت النتيجة المعتمدة',
        };
    }
}
