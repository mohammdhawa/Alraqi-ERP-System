<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

/**
 * The entries of a task's activity log (tasks design §5.6, round §ط.3).
 * `assigned` (a reassignment) and `locked` (the evaluation) are not written by
 * the tasks core; `review_passed` records that review moved to the assignee's
 * current manager (§4, Q2; plan D5).
 */
enum TaskEventType: string
{
    case Created = 'created';
    case Assigned = 'assigned';
    case Seen = 'seen';
    case Started = 'started';
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Returned = 'returned';
    case ExtensionRequested = 'extension_requested';
    case ExtensionApproved = 'extension_approved';
    case ExtensionRejected = 'extension_rejected';
    case Edited = 'edited';
    case CollaboratorAdded = 'collaborator_added';
    case CollaboratorRemoved = 'collaborator_removed';
    case Cancelled = 'cancelled';
    case Locked = 'locked';
    case ReviewPassed = 'review_passed';

    public function label(): string
    {
        return match ($this) {
            self::Created             => 'أُنشئت المهمة',
            self::Assigned            => 'أُسندت المهمة',
            self::Seen                => 'اطّلع المنفّذ',
            self::Started             => 'بدأ التنفيذ',
            self::Submitted           => 'رُفعت للمراجعة',
            self::Accepted            => 'اعتُمدت',
            self::Returned            => 'أُعيدت',
            self::ExtensionRequested  => 'طُلب تمديد',
            self::ExtensionApproved   => 'وُوفق على التمديد',
            self::ExtensionRejected   => 'رُفض التمديد',
            self::Edited              => 'عُدّلت',
            self::CollaboratorAdded   => 'أُضيف متعاون',
            self::CollaboratorRemoved => 'أُزيل متعاون',
            self::Cancelled           => 'أُلغيت',
            self::Locked              => 'قُفلت',
            self::ReviewPassed        => 'انتقلت المراجعة',
        };
    }
}
