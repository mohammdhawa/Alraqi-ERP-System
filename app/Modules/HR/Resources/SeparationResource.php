<?php

declare(strict_types=1);

namespace App\Modules\HR\Resources;

use App\Modules\Approvals\Enums\StepStatus;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Support\WorkPeriods;
use Illuminate\Support\Carbon;

/**
 * One leaving, as a row of the page and as a record (end-of-service design
 * §12). Built rather than wrapped, since the page's rows are not all records.
 */
final class SeparationResource
{
    public const LOADS = ['employee.department', 'employee.jobTitle', 'employee.pastPeriods', 'unit', 'nextManager', 'recorder.employee', 'canceller.employee', 'approval.steps.approver'];

    /**
     * @param  ?array<string, int>  $open  what is still open today; a closed one shows what was at its closing
     * @return array<string, mixed>
     */
    public static function row(EmployeeSeparation $record, string $today, ?array $open): array
    {
        return [
            'id'          => (int) $record->getKey(),
            'employee'    => self::employee($record->employee),
            'state'       => $record->status->toArray(),
            'reason'      => $record->reason->toArray(),
            'company'     => $record->company,
            'last_day'    => $record->last_day->toDateString(),
            'returned_on' => WorkPeriods::of($record->employee)->after($record),
            'days_left'   => $record->status->isOpen() ? (int) Carbon::parse($today)->diffInDays(Carbon::parse($record->last_day->toDateString())) : null,
            'open'        => $open ?? self::snapshot($record->handover),
        ];
    }

    /** @return array<string, mixed> the same keys for someone who left with no reason on record */
    public static function unrecorded(Employee $employee): array
    {
        return [
            'id'          => null,
            'employee'    => self::employee($employee),
            'state'       => null,
            'reason'      => null,
            'company'     => null,
            'last_day'    => $employee->termination_date?->toDateString(),
            'returned_on' => null,
            'days_left'   => null,
            'open'        => null,
        ];
    }

    /**
     * @param  ?array<string, mixed>  $handover  the list, live until it is closed and as written then
     * @return array<string, mixed>
     */
    public static function record(EmployeeSeparation $record, User $reader, string $today, ?array $handover): array
    {
        $manages = EmployeeSeparations::manages($reader, $record->employee);
        $isOpen = $record->status->isOpen();
        $step = $record->approval?->steps->last();
        $decided = in_array($step?->status, [StepStatus::Approved, StepStatus::Rejected], true) ? $step : null;

        return [
            ...self::row($record, $today, self::snapshot($handover)),
            'explanation' => $record->explanation,
            'note'        => $record->note,
            'starts_on'   => $record->starts_on?->toDateString(),
            'unit'        => $record->unit === null ? null : [
                'id'           => (int) $record->unit->getKey(),
                'name'         => $record->unit->name,
                'next_manager' => EmployeeStub::from($record->nextManager),
                'leave_vacant' => $record->leave_vacant,
            ],
            'recorded_by'   => EmployeeStub::from($record->recorder?->employee),
            'recorded_at'   => $record->created_at?->toIso8601String(),
            'approval_id'   => $record->approval === null ? null : (int) $record->approval->getKey(),
            'decided_by'    => EmployeeStub::from($decided?->approver),
            'refusal_note'  => $decided?->status === StepStatus::Rejected ? $decided->note : null,
            'approved_at'   => $record->approved_at?->toIso8601String(),
            'closed_at'     => $record->closed_at?->toIso8601String(),
            'cancelled_by'  => EmployeeStub::from($record->canceller?->employee),
            'cancel_reason' => $record->cancel_reason,
            'handover'      => $handover,
            'can'           => [
                'decide'      => $step?->isPending() === true && self::holds($step, $reader),
                'cancel'      => $manages && $isOpen,
                'change_unit' => $manages && $isOpen && $record->department_id !== null,
                'correct'     => $manages && ! $isOpen && $record->closed_at !== null,
            ],
        ];
    }

    private static function holds(ApprovalStep $step, User $reader): bool
    {
        return $reader->employee_id !== null && (int) $step->approver_id === (int) $reader->employee_id;
    }

    /** @return array<string, mixed> */
    private static function employee(Employee $employee): array
    {
        return [
            ...EmployeeStub::from($employee),
            'department' => $employee->department?->only(['id', 'name']),
            'job_title'  => $employee->jobTitle?->only(['id', 'name']),
        ];
    }

    /**
     * @param  ?array<string, mixed>  $handover
     * @return ?array<string, int>
     */
    private static function snapshot(?array $handover): ?array
    {
        return $handover === null ? null : [
            'tasks'       => $handover['tasks']['count'],
            'approvals'   => $handover['approvals'],
            'documents'   => $handover['documents'],
            'evaluations' => $handover['evaluations'],
            'custody'     => $handover['custody']['count'] ?? null,   // not written down before there was custody
            'to_settle'   => $handover['to_settle'],
        ];
    }
}
