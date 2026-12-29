<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\NotIssuedReason;

/**
 * One evaluation in a report (plan R3): issued and read from the version
 * that stands, not issued with its reason, or still pending (counted, never
 * shown).
 */
final readonly class ResultRow
{
    public const ISSUED = 'issued';

    public const NOT_ISSUED = 'not_issued';

    public const PENDING = 'pending';

    /**
     * @param  array<int, ?float>  $criteria  criterion number → its final score
     * @param  ?array{scheduled_days: ?int, leave_days: ?int, absences: int, late: int, early: int, missing_checkouts: int}  $attendance  null when no attendance criterion was scored
     * @param  ?array{counted: int, on_time: int, late: int, not_done: int}  $tasks
     */
    public function __construct(
        public int $evaluationId,
        public Employee $employee,
        public ?Department $unit,
        public ?Department $division,
        public Quarter $quarter,
        public string $state,
        public ?float $result = null,
        public ?Band $band = null,
        public array $criteria = [],
        public ?array $attendance = null,
        public ?array $tasks = null,
        public ?string $trainingNeed = null,
        public ?NotIssuedReason $notIssuedReason = null,
    ) {}

    public function issued(): bool
    {
        return $this->state === self::ISSUED;
    }
}
