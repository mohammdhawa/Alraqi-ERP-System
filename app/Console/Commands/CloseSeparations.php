<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\HR\Services\SeparationClosing;
use Illuminate\Console\Command;

/**
 * hr:separations-close — ends the services whose last day is over
 * (end-of-service design §6). Scheduled hourly in routes/console.php; a missed
 * run is made up by the next.
 */
class CloseSeparations extends Command
{
    protected $signature = 'hr:separations-close';

    protected $description = 'End the services of employees whose last day is over.';

    public function handle(SeparationClosing $closing): int
    {
        $counts = $closing->run(now());

        $this->info("closed: {$counts['closed']}, failed: {$counts['failed']}");

        return self::SUCCESS;
    }
}
