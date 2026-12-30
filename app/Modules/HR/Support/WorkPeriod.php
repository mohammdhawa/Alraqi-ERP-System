<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Models\EmployeeSeparation;

/** One period of someone's work here; both days are days of work. */
final readonly class WorkPeriod
{
    /**
     * @param  ?string  $from  null when no hire date is known
     * @param  ?string  $to  null while it goes on, or when no last day is known
     * @param  ?EmployeeSeparation  $record  what ended it
     */
    public function __construct(
        public ?string $from,
        public ?string $to,
        public ?EmployeeSeparation $record = null,
    ) {}
}
