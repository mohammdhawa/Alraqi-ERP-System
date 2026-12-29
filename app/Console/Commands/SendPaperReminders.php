<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Services\PaperReminders;
use Illuminate\Console\Command;

/**
 * hr:papers-daily — the employee file's morning (employee file design §7).
 * Scheduled daily at 08:00 company time in routes/console.php.
 */
class SendPaperReminders extends Command
{
    protected $signature = 'hr:papers-daily';

    protected $description = 'Remind employees and HR of papers that expire, tell HR what waits for review, and delete old rejected files.';

    public function handle(PaperReminders $reminders, AttendanceCalendar $calendar): int
    {
        $counts = $reminders->run($calendar->today());

        $this->info(implode(', ', array_map(static fn (string $name, int $count): string => "{$name}: {$count}", array_keys($counts), $counts)));

        return self::SUCCESS;
    }
}
