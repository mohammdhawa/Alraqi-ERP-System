<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Exceptions\SeparationException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeResource;
use App\Modules\Scheduling\Models\EmployeeWorkSchedule;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «إعادة إلى العمل» (end-of-service design §10): the same record, with a new
 * period. The one before stays as its closed record of leaving has it; the
 * hire date becomes the return date. No approval, as hiring needs none.
 *
 * The account stays disabled: enabling it is another person's decision.
 */
class EmployeeReturns
{
    public function __construct(
        private readonly EmployeePapers $papers,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @param  array<string, mixed>  $place  the unit, and whichever of title, grade and employment type changes */
    public function return(Employee $employee, string $returnsOn, array $place, User $by): Employee
    {
        if (EmployeeSeparations::isOwn($by, (int) $employee->getKey())) {
            throw SeparationException::forbidden('إعادتك إلى العمل يسجّلها شخص آخر.');
        }

        return DB::transaction(function () use ($employee, $returnsOn, $place): Employee {
            $this->papers->lock($employee);
            $employee->refresh();

            if ($employee->status !== EmployeeStatus::Terminated) {
                throw SeparationException::conflict('هذا الموظف على رأس عمله.');
            }
            $ended = $this->endedOn($employee) ?? throw SeparationException::conflict('أكمِل سبب انتهاء خدمته وآخر يوم عمل أولاً.');

            if ($returnsOn <= $ended) {
                throw ValidationException::withMessages(['returns_on' => "تاريخ العودة يجب أن يكون بعد {$ended}."]);
            }
            if ($returnsOn > $this->calendar->today()) {
                throw ValidationException::withMessages(['returns_on' => 'تاريخ العودة لا يكون في المستقبل.']);
            }

            // Its hooks end the postings of the last period with it, and open one for the new.
            $employee->update([
                ...$place,
                'status'           => EmployeeStatus::Active,
                'hire_date'        => $returnsOn,
                'termination_date' => null,
            ]);

            return $employee;
        });
    }

    /**
     * What the form is filled with, the last period's; null for whoever cannot
     * be returned. The grade is left out for whoever may not see pay.
     *
     * @return array<string, mixed>|null
     */
    public function startsFrom(Employee $employee, User $reader): ?array
    {
        $ended = $employee->status === EmployeeStatus::Terminated ? $this->endedOn($employee) : null;
        if ($ended === null) {
            return null;
        }

        $unitId = $employee->department_id === null ? null : (int) $employee->department_id;
        $seesPay = RequestRowScopes::forUser($reader, EmployeeResource::VIEW_SALARY)->covers($unitId);

        return [
            'earliest'        => Carbon::parse($ended)->addDay()->toDateString(),
            'department'      => $employee->department?->only(['id', 'name']),
            'job_title'       => $employee->jobTitle?->only(['id', 'name']),
            'employment_type' => $employee->employment_type?->value,
            ...($seesPay ? ['organizational_grade' => $employee->organizational_grade] : []),
            // Theirs again on their return (plan R1); null is the company's own.
            'schedule'        => EmployeeWorkSchedule::query()->where('employee_id', $employee->getKey())
                ->inForceOn($this->calendar->today())->with('schedule')->first()?->schedule->only(['id', 'name']),
            'account'         => self::account($employee),
        ];
    }

    /** @return array{id: int, is_active: bool}|null */
    public static function account(Employee $employee): ?array
    {
        return $employee->user === null ? null : ['id' => (int) $employee->user->getKey(), 'is_active' => (bool) $employee->user->is_active];
    }

    /** The last day of the period on record; null while no record says when they left. */
    private function endedOn(Employee $employee): ?string
    {
        return $employee->pastPeriods()->get()->last()?->last_day->toDateString();
    }
}
