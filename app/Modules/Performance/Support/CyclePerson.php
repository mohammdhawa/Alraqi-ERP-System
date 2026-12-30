<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\HR\Models\Employee;

/** One person a cycle covers: where they count, and who evaluates them (evaluation design §7.1). */
final readonly class CyclePerson
{
    /**
     * @param  string  $from  the first day of theirs in the quarter
     * @param  string  $to  the last: the quarter's end, or their last day of work
     * @param  int  $days  calendar days employed between the two, those between two periods of work left out
     * @param  ?int  $divisionId  the إدارة their unit is or sits in; the root's id for its own staff
     * @param  bool  $asManager  they count in the unit they manage
     * @param  bool  $boardOnly  filed under مجلس الإدارة while managing no unit: HR files them properly
     */
    public function __construct(
        public Employee $employee,
        public string $from,
        public string $to,
        public int $days,
        public ?int $departmentId,
        public ?int $divisionId,
        public ?int $jobTitleId,
        public ?int $evaluatorId,
        public bool $asManager,
        public bool $boardOnly,
    ) {}
}
