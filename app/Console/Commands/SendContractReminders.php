<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Services\ContractReminders;
use Illuminate\Console\Command;

/**
 * hr:contracts-daily — the contracts' morning (contracts design §6).
 * Scheduled daily at 08:00 company time in routes/console.php.
 */
class SendContractReminders extends Command
{
    protected $signature = 'hr:contracts-daily';

    protected $description = 'Remind HR, managers and employees of contracts that end, and HR of those that have ended.';

    public function handle(ContractReminders $reminders, AttendanceCalendar $calendar): int
    {
        $counts = $reminders->run($calendar->today());

        $this->info(implode(', ', array_map(static fn (string $name, int $count): string => "{$name}: {$count}", array_keys($counts), $counts)));

        return self::SUCCESS;
    }
}
