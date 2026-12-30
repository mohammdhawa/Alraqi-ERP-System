<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Approvals\Enums\RejectionPolicy;
use App\Modules\Approvals\Enums\SkipReason;
use App\Modules\Approvals\Services\ApprovalService;
use App\Modules\Approvals\Support\ApprovalRoute;
use App\Modules\Approvals\Support\StepDefinition;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Exceptions\SeparationException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Resources\SeparationResource;
use App\Modules\HR\Support\SeparationDetails;
use App\Modules\HR\Support\WorkPeriods;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What HR does with the ending of someone's service (end-of-service design §4,
 * §9). The caller has checked the permission over the employee; what holds for
 * everyone is here.
 *
 * NOBODY WRITES OR READS THEIR OWN, the administrator included, which is why
 * it is not a policy: `Gate::before` lets an administrator past every one.
 */
class EmployeeSeparations
{
    public const PERMISSION = 'hr.separations.manage';

    public function __construct(
        private readonly EmployeePapers $papers,
        private readonly UnitSuccession $units,
        private readonly UnitManagers $managers,
        private readonly ApprovalService $approvals,
        private readonly SeparationOutcome $outcome,
        private readonly HandoverList $handover,
        private readonly SeparationNotifier $notifier,
        private readonly EmployeeReturns $returns,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public static function isOwn(?User $user, int $employeeId): bool
    {
        return $user?->employee_id !== null && (int) $user->employee_id === $employeeId;
    }

    /** Whether this user manages the end of this person's service, and so reads it: never their own. */
    public static function manages(User $user, Employee $employee): bool
    {
        return ! self::isOwn($user, (int) $employee->getKey())
            && RequestRowScopes::forUser($user, self::PERMISSION)->covers($employee->department_id === null ? null : (int) $employee->department_id);
    }

    /** Whoever manages it, and whoever its approval was sent to: never the person themself. */
    public static function mayRead(User $user, EmployeeSeparation $record): bool
    {
        if (self::isOwn($user, (int) $record->employee_id)) {
            return false;
        }

        return self::manages($user, $record->employee)
            || ($user->employee_id !== null && $record->approval?->steps->contains('approver_id', $user->employee_id) === true);
    }

    /** @return array<string, mixed> one record, for someone who may read it */
    public function describe(EmployeeSeparation $record, User $reader): array
    {
        $record->loadMissing(SeparationResource::LOADS);
        $today = $this->calendar->today();

        // Worked out until it is closed, and as it was written then.
        $handover = $record->status->isOpen()
            ? $this->handover->for($record->employee, $record->last_day->toDateString(), $today)
            : $record->handover;

        return SeparationResource::record($record, $reader, $today, $handover);
    }

    /**
     * What the form needs before anything is sent, and what came before it.
     *
     * @return array<string, mixed>
     */
    public function form(Employee $employee, ?string $lastDay, User $reader): array
    {
        abort_if(self::isOwn($reader, (int) $employee->getKey()), 404);

        $records = $employee->separations()->with(SeparationResource::LOADS)->orderByDesc('last_day')->orderByDesc('id')->get();
        $open = $records->first(static fn (EmployeeSeparation $record): bool => $record->status->isOpen());
        $described = $records->mapWithKeys(fn (EmployeeSeparation $record): array => [$record->getKey() => $this->describe($record, $reader)]);

        return [
            'reasons'   => SeparationReason::describeAll(),
            'unit'      => $this->units->unitOf($employee)?->only(['id', 'name']),
            'handover'  => $this->handover->for($employee, $lastDay ?? $open?->last_day->toDateString(), $this->calendar->today()),
            'current'   => $open === null ? null : $described[$open->getKey()],
            'records'   => $described->values()->all(),
            'completes' => self::hasLeft($employee) && ! self::isRecorded($employee),
            'return'    => $this->returns->startsFrom($employee, $reader),
        ];
    }

    /**
     * What HR says of someone's leaving: of one who works here, a request or a
     * leaving approved as it stands; of one who has already left, the reason
     * that was never written down.
     */
    public function store(Employee $employee, SeparationDetails $details, User $by): EmployeeSeparation
    {
        return self::hasLeft($employee) ? $this->complete($employee, $details, $by) : $this->record($employee, $details, $by);
    }

    public function record(Employee $employee, SeparationDetails $details, User $by): EmployeeSeparation
    {
        $this->refuseOwn($employee, $by);
        if ($by->employee === null) {
            throw SeparationException::refused('حسابك غير مرتبط بموظف، فلا يمكنك تسجيل إنهاء خدمة.');
        }

        $record = DB::transaction(function () use ($employee, $details, $by): EmployeeSeparation {
            $this->papers->lock($employee);
            $employee->refresh();

            if (self::hasLeft($employee)) {
                throw SeparationException::conflict('انتهت خدمة هذا الموظف.');
            }
            $this->refuseSecond($employee);
            $unit = $this->units->check($employee, $details->nextManagerId, $details->leaveVacant, $by);
            $this->checkLastDay($employee->hire_date, $details->lastDay);

            $record = EmployeeSeparation::create([
                'employee_id' => $employee->getKey(),
                ...$details->columns(),
                'status'      => SeparationStatus::Pending,
                ...self::choice($unit?->getKey(), $details->nextManagerId, $details->leaveVacant),
                'recorded_by' => $by->getKey(),
            ]);
            $this->decideOrAsk($record, $by);

            return $record;
        });

        return $record->refresh();   // a last day already past has been closed by now
    }

    /**
     * Someone who left before this, or was added as having left (design §11):
     * it writes down what has already happened, so it asks for no approval and
     * changes neither the status nor the account. A unit still theirs is handed
     * over at once.
     */
    public function complete(Employee $employee, SeparationDetails $details, User $by): EmployeeSeparation
    {
        $this->refuseOwn($employee, $by);

        return DB::transaction(function () use ($employee, $details, $by): EmployeeSeparation {
            $this->papers->lock($employee);
            $employee->refresh();

            if (! self::hasLeft($employee) || self::isRecorded($employee)) {
                throw SeparationException::conflict('انتهت خدمة هذا الموظف.');
            }
            $this->refuseSecond($employee);
            $unit = $this->units->check($employee, $details->nextManagerId, $details->leaveVacant, $by);
            $this->checkLastDay($employee->hire_date, $details->lastDay, hasLeft: true);

            $record = EmployeeSeparation::create([
                'employee_id' => $employee->getKey(),
                ...$details->columns(),
                'status'      => SeparationStatus::Closed,
                'starts_on'   => $employee->hire_date,
                'closed_at'   => now(),
                ...self::choice($unit?->getKey(), $details->nextManagerId, $details->leaveVacant),
                'recorded_by' => $by->getKey(),
            ]);
            if ($unit !== null) {
                $this->units->handOver($record);
                if ($record->nextManager !== null) {
                    $this->notifier->unitAssigned($record->nextManager, $unit->name);
                }
            }
            SeparationClosing::endPosting($employee, $details->lastDay);
            $this->outcome->writeLastDay($record, $details->lastDay);

            return $record;
        });
    }

    /** Until it is closed; the approval stands, since it was about the leaving and not the unit. */
    public function changeUnit(EmployeeSeparation $record, ?int $nextManagerId, bool $leaveVacant, User $by): void
    {
        $this->reach($record, $by);

        DB::transaction(function () use ($record, $nextManagerId, $leaveVacant, $by): void {
            $this->papers->lock($record->employee);
            $record->refresh();
            if (! $record->status->isOpen()) {
                throw SeparationException::conflict(self::noLongerOpen($record));
            }
            $unit = $this->units->check($record->employee, $nextManagerId, $leaveVacant, $by);
            $record->update(self::choice($unit?->getKey(), $nextManagerId, $leaveVacant));
        });
    }

    /**
     * What was said of a leaving that is over (design §4.2). The last day
     * carries the posting it ended and the employee's own; the approval, the
     * status and the account stay as they are.
     *
     * @param  array<string, mixed>  $changes  only what was sent: the rest is read under the lock, as another may have just corrected it
     */
    public function correct(EmployeeSeparation $record, array $changes, User $by): void
    {
        $this->reach($record, $by);

        DB::transaction(function () use ($record, $changes): void {
            $this->papers->lock($record->employee);
            $record->refresh();
            if ($record->status !== SeparationStatus::Closed) {
                throw SeparationException::conflict('لم تُغلق هذه الخدمة بعد.');
            }
            $details = SeparationDetails::from([...SeparationDetails::stored($record), ...$changes]);
            $employee = $record->employee;
            // They may have come back since, and left again: only this period is corrected (return-to-work plan R9).
            $back = WorkPeriods::of($employee->load('pastPeriods'))->after($record);
            $this->checkLastDay($record->starts_on, $details->lastDay, hasLeft: true);
            if ($back !== null && $details->lastDay >= $back) {
                throw ValidationException::withMessages(['last_day' => "آخر يوم عمل يجب أن يسبق العودة إلى العمل ({$back})."]);
            }

            $before = $record->last_day->toDateString();
            $record->update($details->columns());

            if ($before === $details->lastDay) {
                return;
            }
            // The one this ending closed: on the old last day, or on its own first when it began after it.
            $posting = $employee->assignments()->when($back, static fn (Builder $query, string $day) => $query->whereDate('from_date', '<', $day))
                ->reorder()->orderByDesc('from_date')->orderByDesc('id')->first();
            $began = (string) $posting?->from_date?->toDateString();
            if ($posting?->to_date?->toDateString() === max($before, $began)) {
                $posting->update(['to_date' => max($details->lastDay, $began)]);
            }
            if ($back === null && self::hasLeft($employee)) {
                $this->outcome->writeLastDay($record, $details->lastDay);
            }
        });
    }

    /** @throws SeparationException for one refused or cancelled, of which nothing changes */
    public function refuseEnded(EmployeeSeparation $record): void
    {
        if (! $record->status->isOpen() && $record->status !== SeparationStatus::Closed) {
            throw SeparationException::conflict(self::noLongerOpen($record));
        }
    }

    /**
     * Until it is closed, by anyone who manages it: a request whose recorder
     * has left would otherwise hold the employee for good (plan S1).
     */
    public function cancel(EmployeeSeparation $record, string $reason, User $by): void
    {
        $this->reach($record, $by);

        DB::transaction(function () use ($record, $reason, $by): void {
            // The approval first, as every decision locks it.
            $approval = $record->approval()->lockForUpdate()->first();
            $this->papers->lock($record->employee);
            $record->refresh();

            if (! $record->status->isOpen()) {
                throw SeparationException::conflict(self::noLongerOpen($record));
            }
            if ($record->status === SeparationStatus::Pending && $approval !== null) {
                $record->update(['cancelled_by' => $by->getKey(), 'cancel_reason' => $reason]);
                $this->approvals->cancel($approval, SkipReason::ClosedByCancellation);
                $record->refresh();
            } else {
                $this->outcome->cancel($record, $by, $reason);
            }
        });
    }

    /** A death, a transfer, or المدير العام recording it: approved as it stands (design §4.2, §4.3). */
    private function decideOrAsk(EmployeeSeparation $record, User $by): void
    {
        $generalManager = $this->managers->generalManager();

        if (! $record->reason->needsApproval() || $by->employee->is($generalManager)) {
            $this->outcome->approve($record);

            return;
        }
        if ($generalManager === null) {
            throw SeparationException::refused('لا يوجد مدير عام في الهيكل التنظيمي، فلا يمكن إرسال الطلب.');
        }
        $this->approvals->submit($record, ApprovalRoute::sequential(
            RejectionPolicy::Ends,
            StepDefinition::namedEmployee((int) $generalManager->getKey()),
        ));
    }

    /** One's own is a 404: whether there is one is what they must not learn here. */
    public function reach(EmployeeSeparation $record, User $by): void
    {
        abort_if(self::isOwn($by, (int) $record->employee_id), 404);

        if (! self::manages($by, $record->employee)) {
            throw SeparationException::forbidden('هذا السجل خارج نطاق صلاحياتك.');
        }
    }

    /** @return array{department_id: ?int, next_manager_id: ?int, leave_vacant: ?bool} */
    private static function choice(?int $unitId, ?int $nextManagerId, bool $leaveVacant): array
    {
        return $unitId === null
            ? ['department_id' => null, 'next_manager_id' => null, 'leave_vacant' => null]
            : ['department_id' => $unitId, 'next_manager_id' => $nextManagerId, 'leave_vacant' => $leaveVacant];
    }

    /** @param  ?Carbon  $began  the first day of the period it ends */
    private function checkLastDay(?Carbon $began, string $lastDay, bool $hasLeft = false): void
    {
        $hired = $began?->toDateString();
        if ($hired !== null && $lastDay < $hired) {
            throw ValidationException::withMessages(['last_day' => "آخر يوم عمل لا يمكن أن يسبق تاريخ التعيين ({$hired})."]);
        }
        if ($hasLeft && $lastDay > $this->calendar->today()) {
            throw ValidationException::withMessages(['last_day' => 'انتهت الخدمة، فلا يكون آخر يوم عمل في المستقبل.']);
        }
    }

    private static function hasLeft(Employee $employee): bool
    {
        return $employee->status === EmployeeStatus::Terminated;
    }

    /** Whether the reason of someone who has left is on record. */
    private static function isRecorded(Employee $employee): bool
    {
        return $employee->separations()->inState(SeparationStatus::Closed)->exists();
    }

    private function refuseSecond(Employee $employee): void
    {
        if ($employee->separations()->open()->exists()) {
            throw SeparationException::conflict('لهذا الموظف إنهاء خدمة مفتوح.');
        }
    }

    private static function noLongerOpen(EmployeeSeparation $record): string
    {
        return 'لم يعد إنهاء الخدمة مفتوحاً: '.$record->status->label().'.';
    }

    private function refuseOwn(Employee $employee, User $by): void
    {
        if (self::isOwn($by, (int) $employee->getKey())) {
            throw SeparationException::forbidden(SeparationException::OWN);
        }
    }
}
