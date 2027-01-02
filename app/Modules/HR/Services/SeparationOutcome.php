<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Services\CustodyNotifier;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Support\Facades\DB;

/**
 * The one place a leaving is approved, refused or cancelled (end-of-service
 * design §4.2), whoever or whatever decided it. Runs in its caller's
 * transaction, and locks the employee after the approval.
 */
class SeparationOutcome
{
    public function __construct(
        private readonly EmployeePapers $papers,
        private readonly SeparationNotifier $notifier,
        private readonly CustodyNotifier $custody,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public function approve(EmployeeSeparation $record): void
    {
        $this->papers->lock($record->employee);
        $record->update(['status' => SeparationStatus::Approved, 'approved_at' => now()]);
        $this->writeLastDay($record, $record->last_day->toDateString());

        if ($record->approval !== null) {
            $this->notifier->decided($record);
        }
        $this->notifier->approved($record);
        // Over already, it closes below, and Finance is told of that alone.
        if ($record->last_day->toDateString() >= $this->calendar->today()) {
            $this->custody->leaving($record);
        }

        // Decided after the last day: closed at once. Once this is committed,
        // so that a closing that fails leaves the decision standing for the
        // hourly run (plan S6). Resolved here: whoever closes needs the engine
        // that calls this.
        DB::afterCommit(static fn () => rescue(static fn () => app(SeparationClosing::class)->close($record, now())));
    }

    public function reject(EmployeeSeparation $record): void
    {
        $record->update(['status' => SeparationStatus::Rejected]);
        $this->notifier->decided($record, (string) $record->approval?->steps->last()?->note);
    }

    /** Whoever recorded it withdrew it, unless it already says who cancelled it. */
    public function cancel(EmployeeSeparation $record, ?User $by = null, ?string $reason = null): void
    {
        $this->papers->lock($record->employee);
        $wasApproved = $record->status === SeparationStatus::Approved;

        $record->update([
            'status'        => SeparationStatus::Cancelled,
            'cancelled_by'  => $by?->getKey() ?? $record->cancelled_by ?? $record->recorded_by,
            'cancel_reason' => $reason ?? $record->cancel_reason,
        ]);
        if ($wasApproved) {
            $this->writeLastDay($record, null);
            $this->notifier->cancelled($record, $by);
            $this->custody->leavingCancelled($record);
        }
    }

    /**
     * Shifts, swaps and evaluations plan around it. Past the audit trail: the
     * record has its own row there, and this one would tell an employee who
     * works in HR their own last day (design §8, plan S7).
     */
    public function writeLastDay(EmployeeSeparation $record, ?string $day): void
    {
        Employee::withTrashed()->whereKey($record->employee_id)->toBase()->update(['termination_date' => $day, 'updated_at' => now()]);
    }
}
