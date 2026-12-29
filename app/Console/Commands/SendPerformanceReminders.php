<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Performance\Services\EntryReminders;
use App\Modules\Performance\Services\EvaluationRoute;
use App\Modules\Performance\Services\ImprovementPlans;
use App\Modules\Performance\Services\ReviewRequests;
use App\Modules\Performance\Services\RouteReminders;
use Illuminate\Console\Command;

/**
 * performance:daily — the evaluation's morning (evaluation design §9.4,
 * §11.4, §11.8). What a vacated post or a date has settled is settled first,
 * so the messages after it name who holds each step today. Scheduled daily
 * at 08:00 company time in routes/console.php.
 */
class SendPerformanceReminders extends Command
{
    protected $signature = 'performance:daily';

    protected $description = 'Move on the evaluations no one holds, end the plans past their day, and send the evaluation\'s dated notifications.';

    public function handle(
        EvaluationRoute $route,
        ReviewRequests $reviews,
        ImprovementPlans $plans,
        EntryReminders $entry,
        RouteReminders $reminders,
        AttendanceCalendar $calendar,
    ): int {
        $today = $calendar->today();
        $counts = ['moved' => $route->settleAll(), 'reviews_closed' => $reviews->settleAll(), 'plans_ended' => $plans->endThose($today)]
            + $entry->run($today) + $reminders->run($today);

        $this->info(implode(', ', array_map(static fn (string $name, int $count): string => "{$name}: {$count}", array_keys($counts), $counts)));

        return self::SUCCESS;
    }
}
