<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Custody\Services\CustodyReminders;
use Illuminate\Console\Command;

/**
 * custody:daily — reminds employees of what they have not signed for (custody
 * design §5.2). Scheduled daily at 08:00 company time in routes/console.php.
 */
class SendCustodyReminders extends Command
{
    protected $signature = 'custody:daily';

    protected $description = 'Remind employees of custody they were handed and have not signed for.';

    public function handle(CustodyReminders $reminders, AttendanceCalendar $calendar): int
    {
        $this->info("reminded: {$reminders->run($calendar->today())}");

        return self::SUCCESS;
    }
}
