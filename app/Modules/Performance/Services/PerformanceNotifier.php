<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Shared\Support\NotificationEventCatalogue as Events;

/**
 * Every notification of the evaluation (evaluation design §11.8): one a
 * person with a count, pointing at the cycle and naming nobody. Recipients
 * are employees; an inactive account receives nothing.
 */
class PerformanceNotifier
{
    public function __construct(private readonly NotificationService $notifications) {}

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

    private function waiting(int $count, string $dueOn): string
    {
        return "عدد التقييمات بانتظار إدخالك: {$count}. المهلة: {$dueOn}.";
    }

    private function send(int $employeeId, string $type, string $body, PerformanceCycle $cycle): void
    {
        $users = User::query()->where('employee_id', $employeeId)->pluck('id')->map(intval(...))->all();

        $this->notifications->sendToUsers($users, (string) Events::labelOf($type), $body, $type, $cycle);
    }
}
