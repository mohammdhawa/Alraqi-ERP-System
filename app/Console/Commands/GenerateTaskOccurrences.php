<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Tasks\Services\OccurrenceGenerator;
use Illuminate\Console\Command;

/**
 * tasks:generate-occurrences — the tasks design §8 run: each recurring
 * task's occurrences ahead of their due dates, and the series that must stop.
 * Scheduled daily at 08:00 company time, before tasks:daily-reminders
 * (routes/console.php; owner, Q11).
 */
class GenerateTaskOccurrences extends Command
{
    protected $signature = 'tasks:generate-occurrences';

    protected $description = 'Make recurring tasks\' occurrences ahead of their due dates; stop the series that can no longer go on.';

    public function handle(OccurrenceGenerator $generator, AttendanceCalendar $calendar): int
    {
        $counts = $generator->run($calendar->today());

        $this->info("generated: {$counts['generated']}, skipped: {$counts['skipped']}, stopped: {$counts['stopped']}");

        return self::SUCCESS;
    }
}
