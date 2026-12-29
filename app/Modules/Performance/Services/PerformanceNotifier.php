<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\Leaver;
use App\Shared\Support\NotificationEventCatalogue as Events;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Every notification of the evaluation (evaluation design §11.8). Those that
 * count point at the cycle, or at nothing, and name nobody; those about one
 * evaluation point at it, and none ever carries a result. Recipients are
 * employees; an inactive account receives nothing.
 *
 * What an act sends goes after its transaction commits: a batch that fails
 * tells nobody.
 */
class PerformanceNotifier
{
    private const MAX_BODY = 200;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly AttendanceCalendar $calendar,
        private readonly ManagersToday $managers,
    ) {}

    public function entryStarted(int $employeeId, PerformanceCycle $cycle, int $count, string $dueOn): void
    {
        $this->send($employeeId, Events::PERFORMANCE_ENTRY_STARTED, $this->waiting($count, $dueOn), $cycle);
    }

    public function entryDueSoon(int $employeeId, PerformanceCycle $cycle, int $count, string $dueOn): void
    {
        $this->send($employeeId, Events::PERFORMANCE_ENTRY_DUE_SOON, $this->waiting($count, $dueOn), $cycle);
    }

    public function entryPassedUp(int $employeeId, PerformanceCycle $cycle, int $count): void
    {
        $this->send($employeeId, Events::PERFORMANCE_ENTRY_PASSED_UP, "عدد التقييمات التي تأخر مديرها المباشر: {$count}.", $cycle);
    }

    public function hrEntryLate(int $employeeId, PerformanceCycle $cycle, int $count): void
    {
        $this->send($employeeId, Events::PERFORMANCE_HR_ENTRY_LATE, "عدد التقييمات التي تنتظر جزء الموارد البشرية: {$count}.", $cycle);
    }

    public function awaitingDecision(int $employeeId, int $count): void
    {
        $this->send($employeeId, Events::PERFORMANCE_AWAITING_DECISION, "العدد: {$count}.");
    }

    /** @param  array<int, ?int>  $submitters  whoever had submitted each part returned */
    public function returned(PerformanceEvaluation $evaluation, array $submitters, string $reason): void
    {
        $body = mb_substr("تقييم {$evaluation->employee->full_name}: {$reason}", 0, self::MAX_BODY);

        foreach (array_unique(array_filter($submitters)) as $employeeId) {
            $this->afterCommit((int) $employeeId, Events::PERFORMANCE_RETURNED, $body, $evaluation);
        }
    }

    /** A result is out, or the one before it changed or was withdrawn. Nothing is sent to a leaver (plan H11). */
    public function published(PerformanceEvaluation $evaluation, bool $first): void
    {
        $cycle = $evaluation->cycle->period()->label();
        $this->toEmployee($evaluation, Events::PERFORMANCE_PUBLISHED, $first ? "تقييمك عن {$cycle} متاح الآن." : "تحدّث تقييمك عن {$cycle}.");
    }

    public function reviewRequested(PerformanceEvaluation $evaluation, ?int $deciderId, bool $sentBack = false): void
    {
        if ($deciderId !== null) {
            $of = "طلب مراجعة تقييم {$evaluation->employee->full_name}.";
            $this->afterCommit($deciderId, Events::PERFORMANCE_REVIEW_REQUESTED, $sentBack ? "أُعيد إليك {$of}" : "ورد {$of}", $evaluation);
        }
    }

    /** Closed: the employee reads the outcome in their own list, whoever evaluated them in the evaluation. */
    public function reviewDecided(PerformanceEvaluation $evaluation): void
    {
        $this->toEmployee($evaluation, Events::PERFORMANCE_REVIEW_DECIDED, "أُغلق طلب مراجعة تقييم {$evaluation->cycle->period()->label()}.");

        if ($evaluation->manager_submitted_by !== null) {
            $this->afterCommit((int) $evaluation->manager_submitted_by, Events::PERFORMANCE_REVIEW_DECIDED, "أُغلق طلب مراجعة تقييم {$evaluation->employee->full_name}.", $evaluation);
        }
    }

    /** @param  ?int  $managerId  whoever manages the employee today, looked up when not given */
    public function planOpened(ImprovementPlan $plan, ?int $managerId = null): void
    {
        $managerId ??= $this->managers->of(collect([$plan->employee]))[$plan->employee_id];

        if ($managerId !== null) {
            $this->afterCommit($managerId, Events::PERFORMANCE_PLAN_OPENED, "فُتحت خطة تحسين لـ{$plan->employee->full_name}. أضف إليها مهمة واحدة على الأقل.", $plan);
        }
    }

    private function waiting(int $count, string $dueOn): string
    {
        return "عدد التقييمات بانتظار إدخالك: {$count}. المهلة: {$dueOn}.";
    }

    private function toEmployee(PerformanceEvaluation $evaluation, string $type, string $body): void
    {
        if (! Leaver::is($evaluation->employee, $this->calendar->today())) {
            $this->afterCommit((int) $evaluation->employee_id, $type, $body, $evaluation);
        }
    }

    private function afterCommit(int $employeeId, string $type, string $body, Model $about): void
    {
        DB::afterCommit(fn () => $this->send($employeeId, $type, $body, $about));
    }

    private function send(int $employeeId, string $type, string $body, ?Model $about = null): void
    {
        $users = User::query()->where('employee_id', $employeeId)->pluck('id')->map(intval(...))->all();

        $this->notifications->sendToUsers($users, (string) Events::labelOf($type), $body, $type, $about);
    }
}
