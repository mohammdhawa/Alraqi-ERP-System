<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Services\SeparationReminders;
use Illuminate\Console\Command;

/**
 * hr:separations-daily — the end of service's morning (its design §8).
 * Scheduled daily at 08:00 company time in routes/console.php.
 */
class SendSeparationReminders extends Command
{
    protected $signature = 'hr:separations-daily';

    protected $description = 'Remind HR of last days that come, and of those that passed with no decision.';

    public function handle(SeparationReminders $reminders, AttendanceCalendar $calendar): int
    {
        $counts = $reminders->run($calendar->today());

        $this->info("soon: {$counts['soon']}, overdue: {$counts['overdue']}");

        return self::SUCCESS;
    }
}
