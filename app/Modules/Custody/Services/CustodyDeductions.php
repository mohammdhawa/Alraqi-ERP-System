<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Approvals\Enums\RejectionPolicy;
use App\Modules\Approvals\Enums\SkipReason;
use App\Modules\Approvals\Services\ApprovalService;
use App\Modules\Approvals\Support\ApprovalRoute;
use App\Modules\Approvals\Support\StepDefinition;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\Custody\Support\Dollars;
use App\Modules\Documents\Services\UnitManagers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Proposing that an amount be taken, and what becomes of one afterwards
 * (custody design §7). NO MONEY IS TAKEN WITHOUT المدير العام: every one goes
 * to them, and `DeductionOutcome` alone writes what they decided.
 */
class CustodyDeductions
{
    public function __construct(
        private readonly CustodyIncidents $incidents,
        private readonly DeductionOutcome $outcome,
        private readonly ApprovalService $approvals,
        private readonly UnitManagers $managers,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public function propose(CustodyIncident $incident, string $amount, User $by): CustodyDeduction
    {
        CustodyReach::refuseOwn($by, (int) $incident->handover->employee_id);
        if ($by->employee === null) {
            throw CustodyException::refused('حسابك غير مرتبط بموظف، فلا يمكنك اقتراح حسم.');
        }

        return DB::transaction(function () use ($incident, $amount, $by): CustodyDeduction {
            $locked = $this->incidents->locked($incident);
            if (! $locked->handover->wasSigned()) {
                throw CustodyException::refused('لم يوقّع الموظف استلامها، فلا يُقترح حسم.');
            }
            if ($locked->liveDeduction()->exists()) {
                throw CustodyException::conflict(CustodyIncidents::SETTLED);
            }
            if (Dollars::exceeds($amount, $locked->value)) {
                throw ValidationException::withMessages(['amount' => 'الحسم أكبر من القيمة المسجّلة.']);
            }
            $generalManager = $this->managers->generalManager();
            if ($generalManager === null) {
                throw CustodyException::refused('لا يوجد مدير عام في الهيكل التنظيمي، فلا يمكن إرسال الاقتراح.');
            }
            if ((int) $generalManager->getKey() === (int) $locked->handover->employee_id) {
                throw CustodyException::refused('لا يُقترح حسم على المدير العام من هنا.');
            }

            $deduction = $locked->deductions()->create([
                'amount'      => $amount,
                'status'      => DeductionStatus::Waiting,
                'recorded_by' => $by->getKey(),
            ])->refresh()->setRelation('incident', $locked);
            $locked->update(['no_deduction_reason' => null]);

            if ($by->employee->is($generalManager)) {
                $this->outcome->approve($deduction);
            } else {
                $this->approvals->submit($deduction, ApprovalRoute::sequential(
                    RejectionPolicy::Ends,
                    StepDefinition::namedEmployee((int) $generalManager->getKey()),
                ));
            }

            return $deduction;
        });
    }

    /** One waiting, or approved and not yet taken: «وُجد» does not do it by itself. */
    public function cancel(CustodyDeduction $deduction, string $reason, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $deduction->incident->handover->employee_id);

        DB::transaction(function () use ($deduction, $reason, $by): void {
            // The approval first, as every decision locks it.
            $approval = $deduction->approval()->lockForUpdate()->first();
            $locked = $this->locked($deduction);

            if (! in_array($locked->status, [DeductionStatus::Waiting, DeductionStatus::Approved], true)) {
                throw CustodyException::conflict(self::moved());
            }
            if ($locked->status === DeductionStatus::Waiting && $approval !== null) {
                $locked->update(['cancelled_by' => $by->getKey(), 'cancel_reason' => $reason]);
                $this->approvals->cancel($approval, SkipReason::ClosedByCancellation);
            } else {
                $this->outcome->cancel($locked, $by, $reason);
            }
        });
    }

    /** «نُفّذ», by hand until payroll does it. It is not undone here. */
    public function take(CustodyDeduction $deduction, string $day, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $deduction->incident->handover->employee_id);

        DB::transaction(function () use ($deduction, $day, $by): void {
            $locked = $this->locked($deduction);
            if ($locked->status !== DeductionStatus::Approved) {
                throw CustodyException::conflict(self::moved());
            }
            $approved = $locked->approved_at->copy()->setTimezone($this->calendar->timezone())->toDateString();
            if ($day < $approved) {
                throw ValidationException::withMessages(['taken_on' => "يوم التنفيذ قبل اعتماد الحسم ({$approved})."]);
            }
            $locked->update(['status' => DeductionStatus::Taken, 'taken_on' => $day, 'taken_by' => $by->getKey()]);
        });
    }

    private function locked(CustodyDeduction $deduction): CustodyDeduction
    {
        $incident = $this->incidents->locked($deduction->incident);

        return CustodyDeduction::query()->lockForUpdate()->findOrFail($deduction->getKey())->setRelation('incident', $incident);
    }

    private static function moved(): string
    {
        return 'لا يمكن ذلك في حالة الحسم الحالية.';
    }
}
