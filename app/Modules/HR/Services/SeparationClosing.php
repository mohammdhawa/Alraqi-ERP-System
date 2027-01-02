<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Enums\SkipReason;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Services\ApprovalService;
use App\Modules\Attendance\Services\LastDuty;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Custody\Services\CustodyNotifier;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Scheduling\Models\ShiftSwap;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ends the services whose last day is over (end-of-service design §6): the
 * unit, what they had asked, the status and the account, the posting and the
 * record, all of it or none. Run hourly, and at once for a decision that came
 * after the last day.
 */
class SeparationClosing
{
    public function __construct(
        private readonly EmployeePapers $papers,
        private readonly LastDuty $lastDuty,
        private readonly HandoverList $handover,
        private readonly UnitSuccession $units,
        private readonly ApprovalService $approvals,
        private readonly AttendanceCalendar $calendar,
        private readonly SeparationNotifier $notifier,
        private readonly CustodyNotifier $custody,
    ) {}

    /** @return array{closed: int, failed: int} */
    public function run(CarbonInterface $now): array
    {
        $counts = ['closed' => 0, 'failed' => 0];
        $due = EmployeeSeparation::query()->inState(SeparationStatus::Approved)
            ->whereDate('last_day', '<', $this->today($now))->orderBy('last_day')->orderBy('id')->get();

        foreach ($due as $record) {
            // One that fails does not stop the others: it is tried again the next hour.
            try {
                $counts['closed'] += (int) $this->close($record, $now);
            } catch (Throwable $failure) {
                report($failure);
                $counts['failed']++;
                $this->failed($record);
            }
        }

        return $counts;
    }

    /** @return bool false when it was not to be closed: cancelled meanwhile, closed already, or not over yet */
    public function close(EmployeeSeparation $record, CarbonInterface $now): bool
    {
        // Read before the transaction: a plain read inside it, ahead of the
        // lock, would fix what it sees at that moment, and a second run that
        // waited here would close what the first had closed or HR cancelled.
        $person = $record->employee;

        return DB::transaction(function () use ($record, $person, $now): bool {
            // Approvals before the employee, as every decision locks them.
            $undecided = $this->undecided((int) $person->getKey());
            $this->papers->lock($person);
            $record = EmployeeSeparation::query()->findOrFail($record->getKey());
            $employee = $record->employee;
            $lastDay = $record->last_day->toDateString();

            if ($record->status !== SeparationStatus::Approved || ! $this->lastDuty->isOver($employee, $lastDay, $now)) {
                return false;
            }

            // Before anything below changes what it counts.
            $handover = $this->handover->for($employee, $lastDay, $this->today($now));

            foreach ($undecided as $approval) {
                $this->approvals->cancel($approval, SkipReason::RequesterLeft);
            }
            $unit = $this->units->handOver($record);
            $employee->update(['status' => EmployeeStatus::Terminated]);   // which disables the account
            self::endPosting($employee, $lastDay);
            $handover['unit'] = $unit;
            $record->update([
                'status'    => SeparationStatus::Closed,
                'closed_at' => now(),
                'starts_on' => $employee->hire_date,
                'handover'  => $handover,
            ]);

            $this->notifier->closed($record, $handover);
            $this->custody->left($record);
            if ($unit !== null && $unit['manager_id'] !== null) {
                $this->notifier->unitAssigned($record->nextManager, $unit['name']);
            }

            return true;
        }, attempts: 3);
    }

    /** @return Collection<int, Approval> their own leave, exchanges and requests, locked in one order */
    private function undecided(int $employeeId): Collection
    {
        return Approval::query()
            ->where('requested_by', $employeeId)
            ->whereIn('approvable_type', [(new LeaveRequest)->getMorphClass(), (new ShiftSwap)->getMorphClass(), (new AdministrativeRequest)->getMorphClass()])
            ->where('status', ApprovalStatus::Pending)
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** On the last day; or on its own first day, when it began after it (plan S11). */
    public static function endPosting(Employee $employee, string $lastDay): void
    {
        $open = $employee->currentAssignment()->first();
        $open?->update(['to_date' => max($lastDay, (string) $open->from_date?->toDateString())]);
    }

    /** HR is told once, whatever it takes to close it. */
    private function failed(EmployeeSeparation $record): void
    {
        $first = EmployeeSeparation::query()->whereKey($record->getKey())->whereNull('failed_notified_at')
            ->toBase()->update(['failed_notified_at' => now()]);

        if ($first === 1) {
            $this->notifier->failed($record);
        }
    }

    private function today(CarbonInterface $now): string
    {
        return CarbonImmutable::instance($now)->setTimezone($this->calendar->timezone())->toDateString();
    }
}
