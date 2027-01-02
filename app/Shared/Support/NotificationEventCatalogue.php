<?php

declare(strict_types=1);

namespace App\Shared\Support;

/**
 * NotificationEventCatalogue
 *
 * The vocabulary of `notifications.type`: which events the app notifies on,
 * and what each is called in Arabic (work order §4.3, mapping §8,
 * EMPLOYEE_APP_REQUIREMENTS.md §5.7).
 *
 * THE AuditEventCatalogue PATTERN, for the same reason: `type` is a free
 * string column, rows written before an event was catalogued must still read,
 * and an unknown type serialises with `type_label: null` so the client shows
 * the raw key — a wrong label is worse than none. A lens the reader applies,
 * never a constraint on the writer.
 *
 * ⚠️ WHEN YOU SEND A NEW TYPE, add it here in the same commit, and pass it as
 * one of these constants. NotificationEventCatalogueTest finds every `type:`
 * of a sendTo…() call under app/ and fails on one this class does not list.
 *
 * The names are `subject.event`, dotted, so the app can route a tap by prefix
 * (a `leave.*` notification opens the leave screen) and the reference
 * (`reference_type` / `reference_id`) picks the row.
 *
 * Only the v1 events are here. The spec's other triggers — salary deposited,
 * salary updated, circular, contract ending — have no source until payroll,
 * documents and contracts exist; they are added with the code that sends them.
 */
final class NotificationEventCatalogue
{
    // Leave — to the requester (or the employee an excuse concerns).
    public const LEAVE_SUBMITTED = 'leave.submitted';

    public const LEAVE_APPROVED = 'leave.approved';

    public const LEAVE_REJECTED = 'leave.rejected';

    public const LEAVE_CANCELLED = 'leave.cancelled';

    public const LEAVE_EXCUSE_FILED = 'leave.excuse_filed';

    public const LEAVE_EXCUSE_CANCELLED = 'leave.excuse_cancelled';

    // Leave — to the employee whose approved leave HR cut short or cancelled
    // because they came back to work (legacy's leave_returned_to_work).
    public const LEAVE_RETURNED_TO_WORK = 'leave.returned_to_work';

    // Approvals — to the approver whose step just became current.
    public const APPROVAL_STEP_PENDING = 'approval.step_pending';

    // Approvals — to someone a LATER step was reassigned to: on the chain,
    // not yet their turn (legacy's «أصبحت ضمن مسار اعتماد…»).
    public const APPROVAL_STEP_ASSIGNED = 'approval.step_assigned';

    // Attendance — to the employee.
    public const ATTENDANCE_CHECKOUT_REMINDER = 'attendance.checkout_reminder';

    public const ATTENDANCE_MISSING_CHECKOUT = 'attendance.missing_checkout';

    public const ATTENDANCE_RECORD_REJECTED = 'attendance.record_rejected';

    public const ATTENDANCE_RECORD_UNREJECTED = 'attendance.record_unrejected';

    // Work shifts — to the employee whose shift HR changed (piece 2, spec §5.4).
    public const SHIFT_CHANGE_RECORDED = 'shift.change_recorded';

    public const SHIFT_CHANGE_REMOVED = 'shift.change_removed';

    // Duty exchanges — to the requester and the partner (piece 2, spec §6.5).
    public const SHIFT_SWAP_SUBMITTED = 'shift_swap.submitted';

    public const SHIFT_SWAP_REQUESTED = 'shift_swap.requested';

    public const SHIFT_SWAP_WITHDRAWN = 'shift_swap.withdrawn';

    public const SHIFT_SWAP_APPROVED = 'shift_swap.approved';

    public const SHIFT_SWAP_REJECTED = 'shift_swap.rejected';

    public const SHIFT_SWAP_CANCELLED = 'shift_swap.cancelled';

    // Documents between managers — to the creator, and to the system
    // administrators when a unit has no stamp.
    public const DOCUMENT_APPROVED = 'document.approved';

    public const DOCUMENT_REJECTED = 'document.rejected';

    public const DOCUMENT_REJECTED_BY_MANAGER = 'document.rejected_by_manager';

    public const DOCUMENT_STAMP_MISSING = 'document.stamp_missing';

    // Documents — to the creator, when the system administrator closes a
    // stuck document «لم يُستكمل» (documents design §7.8).
    public const DOCUMENT_NOT_COMPLETED = 'document.not_completed';

    // Documents to employees — to the recipient, when one of HR's managers
    // sends them a document to sign (documents to employees, piece 4).
    public const DOCUMENT_AWAITING_SIGNATURE = 'document.awaiting_signature';

    // Documents to employees — to the sender, when the employee signs
    // «قرأت ووافقت» or refuses with a reason.
    public const DOCUMENT_SIGNED = 'document.signed';

    public const DOCUMENT_REFUSED = 'document.refused';

    // Announcements — to every recipient, when the system administrator or
    // the HR manager sends one (documents design §12). Its tap opens
    // /api/me/announcements/{id}.
    public const ANNOUNCEMENT_SENT = 'announcement.sent';

    // Tasks (tasks design §11). Every one carries reference_type `task`, so
    // a tap opens the task.
    public const TASK_ASSIGNED = 'task.assigned';

    public const TASK_COLLABORATOR_ADDED = 'task.collaborator_added';

    public const TASK_CANCELLED = 'task.cancelled';

    public const TASK_SUBMITTED = 'task.submitted';

    public const TASK_ACCEPTED = 'task.accepted';

    public const TASK_RETURNED = 'task.returned';

    public const TASK_EXTENSION_REQUESTED = 'task.extension_requested';

    public const TASK_EXTENSION_DECIDED = 'task.extension_decided';

    public const TASK_COMMENTED = 'task.commented';

    public const TASK_DUE_TOMORROW = 'task.due_tomorrow';

    public const TASK_OVERDUE_DIGEST = 'task.overdue_digest';

    public const TASK_REVIEW_PASSED = 'task.review_passed';

    public const TASK_SERIES_STOPPED = 'task.series_stopped';

    // The performance evaluation (evaluation design §11.8). Entry's carry
    // reference_type `performance_cycle` and a count, and name nobody; the
    // daily digest has a count and no reference; the rest carry the
    // evaluation or the improvement plan. None carries a result.
    public const PERFORMANCE_ENTRY_STARTED = 'performance.entry_started';

    public const PERFORMANCE_ENTRY_DUE_SOON = 'performance.entry_due_soon';

    public const PERFORMANCE_ENTRY_PASSED_UP = 'performance.entry_passed_up';

    public const PERFORMANCE_HR_ENTRY_LATE = 'performance.hr_entry_late';

    public const PERFORMANCE_RETURNED = 'performance.returned';

    public const PERFORMANCE_AWAITING_DECISION = 'performance.awaiting_decision';

    public const PERFORMANCE_PUBLISHED = 'performance.published';

    public const PERFORMANCE_REVIEW_REQUESTED = 'performance.review_requested';

    public const PERFORMANCE_REVIEW_DECIDED = 'performance.review_decided';

    public const PERFORMANCE_PLAN_OPENED = 'performance.plan_opened';

    public const PAPER_ACCEPTED = 'paper.accepted';

    public const PAPER_REJECTED = 'paper.rejected';

    public const PAPER_EXPIRING = 'paper.expiring';

    public const PAPER_EXPIRED = 'paper.expired';

    public const PAPERS_EXPIRING = 'papers.expiring';

    public const PAPERS_WAITING = 'papers.waiting';

    public const CONTRACT_EXPIRING = 'contract.expiring';

    public const CONTRACT_OPINION_WANTED = 'contract.opinion_wanted';

    public const CONTRACT_RENEWED = 'contract.renewed';

    public const CONTRACTS_EXPIRING = 'contracts.expiring';

    /** The end of service (its design §8). The person it is about gets none of them. */
    public const SEPARATION_DECIDED = 'separation.decided';

    public const SEPARATION_APPROVED = 'separation.approved';

    public const SEPARATION_CANCELLED = 'separation.cancelled';

    public const SEPARATIONS_ATTENTION = 'separations.attention';

    public const UNIT_MANAGER_ASSIGNED = 'unit.manager_assigned';

    /** Administrative requests (their design §9): to whoever sent it. */
    public const REQUEST_APPROVED = 'request.approved';

    public const REQUEST_REJECTED = 'request.rejected';

    /**
     * Custody (its design §11). To the employee: what was handed to them,
     * corrected, unsigned, returned, lost or damaged, and a deduction once it
     * is approved.
     */
    public const CUSTODY_HANDED = 'custody.handed';

    public const CUSTODY_CORRECTED = 'custody.corrected';

    public const CUSTODY_REMINDER = 'custody.reminder';

    public const CUSTODY_RETURNED = 'custody.returned';

    public const CUSTODY_REPORTED = 'custody.reported';

    public const CUSTODY_DEDUCTION = 'custody.deduction';

    public const CUSTODY_DEDUCTION_CANCELLED = 'custody.deduction_cancelled';

    /** To Finance, never to the person it is about. */
    public const CUSTODY_OBJECTED = 'custody.objected';

    public const CUSTODY_LEAVER = 'custody.leaver';

    /** To whoever proposed a deduction. */
    public const CUSTODY_DECIDED = 'custody.decided';

    /** To المدير العام. */
    public const CUSTODY_WAIVED = 'custody.waived';

    /**
     * Arabic display labels — the `type_label` a client shows verbatim (C20).
     *
     * @var array<string, string>
     */
    private const LABELS = [
        self::LEAVE_SUBMITTED              => 'تم تقديم طلب الإجازة',
        self::LEAVE_APPROVED               => 'تمت الموافقة على الإجازة',
        self::LEAVE_REJECTED               => 'تم رفض الإجازة',
        self::LEAVE_CANCELLED              => 'تم إلغاء الإجازة',
        self::LEAVE_EXCUSE_FILED           => 'تم تسجيل عذر',
        self::LEAVE_EXCUSE_CANCELLED       => 'تم إلغاء العذر',
        self::LEAVE_RETURNED_TO_WORK       => 'تم تعديل إجازتك لعودتك إلى العمل',
        self::APPROVAL_STEP_PENDING        => 'طلب بانتظار موافقتك',
        self::APPROVAL_STEP_ASSIGNED       => 'أصبحت ضمن مسار اعتماد',
        self::ATTENDANCE_CHECKOUT_REMINDER => 'تذكير بتسجيل الانصراف',
        self::ATTENDANCE_MISSING_CHECKOUT  => 'لم يُسجَّل الانصراف',
        self::ATTENDANCE_RECORD_REJECTED   => 'تم رفض سجل الحضور',
        self::ATTENDANCE_RECORD_UNREJECTED => 'تم إلغاء رفض سجل الحضور',
        self::SHIFT_CHANGE_RECORDED        => 'تعديل الوردية',
        self::SHIFT_CHANGE_REMOVED         => 'إلغاء تعديل الوردية',
        self::SHIFT_SWAP_SUBMITTED         => 'تم تقديم طلب تبديل المناوبة',
        self::SHIFT_SWAP_REQUESTED         => 'طلب تبديل مناوبة معك',
        self::SHIFT_SWAP_WITHDRAWN         => 'سحب طلب تبديل المناوبة',
        self::SHIFT_SWAP_APPROVED          => 'تمت الموافقة على تبديل المناوبة',
        self::SHIFT_SWAP_REJECTED          => 'تم رفض تبديل المناوبة',
        self::SHIFT_SWAP_CANCELLED         => 'تم إلغاء تبديل المناوبة',
        self::DOCUMENT_APPROVED            => 'تمت الموافقة على المستند',
        self::DOCUMENT_REJECTED            => 'تم رفض المستند',
        self::DOCUMENT_REJECTED_BY_MANAGER => 'رفض مدير المستند',
        self::DOCUMENT_STAMP_MISSING       => 'ختم وحدة غير مرفوع',
        self::DOCUMENT_NOT_COMPLETED       => 'لم يُستكمل المستند',
        self::DOCUMENT_AWAITING_SIGNATURE  => 'مستند بانتظار توقيع موظف',
        self::DOCUMENT_SIGNED              => 'وقّع موظف على مستند',
        self::DOCUMENT_REFUSED             => 'رفض موظف مستنداً',
        self::ANNOUNCEMENT_SENT            => 'إعلان',
        self::TASK_ASSIGNED                => 'أُسندت إليك مهمة',
        self::TASK_COLLABORATOR_ADDED      => 'أُضفت متعاوناً في مهمة',
        self::TASK_CANCELLED               => 'تم إلغاء المهمة',
        self::TASK_SUBMITTED               => 'مهمة بانتظار مراجعتك',
        self::TASK_ACCEPTED                => 'تم اعتماد المهمة',
        self::TASK_RETURNED                => 'أُعيدت إليك المهمة',
        self::TASK_EXTENSION_REQUESTED     => 'طلب تمديد موعد مهمة',
        self::TASK_EXTENSION_DECIDED       => 'تم البت في طلب التمديد',
        self::TASK_COMMENTED               => 'تعليق جديد على مهمة',
        self::TASK_DUE_TOMORROW            => 'موعد مهمة غداً',
        self::TASK_OVERDUE_DIGEST          => 'مهام متأخرة',
        self::TASK_REVIEW_PASSED           => 'انتقلت إليك مراجعة مهمة',
        self::TASK_SERIES_STOPPED          => 'توقفت مهمة متكررة',
        self::PERFORMANCE_ENTRY_STARTED    => 'بدأ إدخال التقييم',
        self::PERFORMANCE_ENTRY_DUE_SOON   => 'اقتربت مهلة التقييم',
        self::PERFORMANCE_ENTRY_PASSED_UP  => 'انتقل إليك إدخال تقييمات',
        self::PERFORMANCE_HR_ENTRY_LATE    => 'تقييمات الموارد البشرية متأخرة',
        self::PERFORMANCE_RETURNED         => 'أُعيد إليك تقييم',
        self::PERFORMANCE_AWAITING_DECISION => 'تقييمات تنتظر قرارك',
        self::PERFORMANCE_PUBLISHED        => 'صدر تقييمك',
        self::PERFORMANCE_REVIEW_REQUESTED => 'طلب مراجعة تقييم',
        self::PERFORMANCE_REVIEW_DECIDED   => 'انتهت مراجعة التقييم',
        self::PERFORMANCE_PLAN_OPENED      => 'خطة تحسين',
        self::PAPER_ACCEPTED               => 'قُبلت ورقتك',
        self::PAPER_REJECTED               => 'لم تُقبل ورقتك',
        self::PAPER_EXPIRING               => 'ورقة تقترب من الانتهاء',
        self::PAPER_EXPIRED                => 'انتهاء صلاحية ورقة',
        self::PAPERS_EXPIRING              => 'أوراق موظفين تنتهي',
        self::PAPERS_WAITING               => 'أوراق تنتظر المراجعة',
        self::CONTRACT_EXPIRING            => 'عقدك يقترب من الانتهاء',
        self::CONTRACT_OPINION_WANTED      => 'رأيك في تجديد عقد',
        self::CONTRACT_RENEWED             => 'جُدّد عقدك',
        self::CONTRACTS_EXPIRING           => 'عقود موظفين تنتهي',
        self::SEPARATION_DECIDED           => 'قرار في إنهاء خدمة',
        self::SEPARATION_APPROVED          => 'موظف لديك تنتهي خدمته',
        self::SEPARATION_CANCELLED         => 'أُلغي إنهاء خدمة',
        self::SEPARATIONS_ATTENTION        => 'إنهاء خدمة يحتاج متابعة',
        self::UNIT_MANAGER_ASSIGNED        => 'أصبحت مديراً لوحدة',
        self::REQUEST_APPROVED             => 'تمت الموافقة على طلبك',
        self::REQUEST_REJECTED             => 'رُفض طلبك',
        self::CUSTODY_HANDED               => 'عهدة بانتظار توقيعك',
        self::CUSTODY_CORRECTED            => 'صُحّحت عهدة بانتظار توقيعك',
        self::CUSTODY_REMINDER             => 'عهدة لم توقّع استلامها',
        self::CUSTODY_RETURNED             => 'سُجّلت إعادة عهدة',
        self::CUSTODY_REPORTED             => 'فقدان أو تلف عهدة',
        self::CUSTODY_DEDUCTION            => 'حسم على عهدة',
        self::CUSTODY_DEDUCTION_CANCELLED  => 'أُلغي حسم عهدة',
        self::CUSTODY_OBJECTED             => 'اعتراض على عهدة',
        self::CUSTODY_LEAVER               => 'موظف لديه عهد يترك العمل',
        self::CUSTODY_DECIDED              => 'قرار في حسم عهدة',
        self::CUSTODY_WAIVED               => 'فقدان أو تلف بلا حسم',
    ];

    /**
     * Every type the catalogue knows.
     *
     * @return array<int, string>
     */
    public static function eventNames(): array
    {
        return array_keys(self::LABELS);
    }

    /**
     * The Arabic label for a type, or null for an unknown one.
     */
    public static function labelOf(?string $type): ?string
    {
        return $type === null ? null : (self::LABELS[$type] ?? null);
    }
}
