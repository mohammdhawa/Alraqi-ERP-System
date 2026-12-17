<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Performance\Services\EntryReminders;
use Illuminate\Console\Command;

/**
 * performance:daily — the evaluation's dated notifications (evaluation design
 * §11.8): entry due soon, late parts passed up, and HR's late ones. Scheduled
 * daily at 08:00 company time in routes/console.php.
 */
class SendPerformanceReminders extends Command
{
    protected $signature = 'performance:daily';

    protected $description = 'Remind evaluators and HR of evaluations due soon, pass late ones up, and tell HR\'s manager of HR\'s.';

    public function handle(EntryReminders $reminders, AttendanceCalendar $calendar): int
    {
        $counts = $reminders->run($calendar->today());

        $this->info("due_soon: {$counts['due_soon']}, passed_up: {$counts['passed_up']}, hr_late: {$counts['hr_late']}");

        return self::SUCCESS;
    }
}
