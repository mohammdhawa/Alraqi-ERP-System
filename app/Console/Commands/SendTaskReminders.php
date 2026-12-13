<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Tasks\Services\TaskReminders;
use Illuminate\Console\Command;

/**
 * tasks:daily-reminders — the tasks design §11 run: due-tomorrow reminders,
 * the overdue digest, and review passing to a new reviewer. Scheduled daily
 * at 08:00 company time in routes/console.php.
 */
class SendTaskReminders extends Command
{
    protected $signature = 'tasks:daily-reminders';

    protected $description = 'Remind assignees of tasks due on their next working day and of overdue tasks; tell new reviewers.';

    public function handle(TaskReminders $reminders, AttendanceCalendar $calendar): int
    {
        $counts = $reminders->run($calendar->today());

        $this->info("due_tomorrow: {$counts['due_tomorrow']}, overdue: {$counts['overdue']}, review_passed: {$counts['review_passed']}");

        return self::SUCCESS;
    }
}
