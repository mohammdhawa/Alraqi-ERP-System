<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Contracts\ExpectedShifts;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Attendance\Support\Duty;
use App\Modules\HR\Models\Employee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Whether someone's last day at work is over (end-of-service design §6): at
 * midnight, unless that day's shift runs past it. Then it is once they have
 * checked out, or once the shift's attendance closes, so that nobody is signed
 * out of the app in the middle of their last night.
 *
 * The shift, not an open check-in: someone late for a 23:00 shift has not
 * checked in at midnight either. And the last day's own shift, not the whole of
 * a guard's three days, of which the rest are after it.
 */
class LastDuty
{
    public function __construct(
        private readonly ExpectedShifts $shifts,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public function isOver(Employee $employee, string $lastDay, CarbonInterface $now): bool
    {
        $midnight = CarbonImmutable::parse($lastDay, $this->calendar->timezone())->addDay();
        if ($now->lt($midnight)) {
            return false;
        }

        $id = (int) $employee->getKey();
        $shift = $this->shifts->shiftsFor([$id], $lastDay, $lastDay)[$id][$lastDay] ?? null;

        return $shift === null
            || $shift->endsAt->lt($midnight)
            || $now->gte($shift->endsAt->addMinutes($shift->rules()->checkOutClosesMinutes))
            || $this->hasCheckedOut($employee, $lastDay, $shift->startsAt);
    }

    /** Their records carry the date the duty began, which for a guard may be days before. */
    private function hasCheckedOut(Employee $employee, string $lastDay, CarbonInterface $shiftStart): bool
    {
        foreach ($this->shifts->dutiesHolding($employee, $shiftStart) as $duty) {
            if ($this->includes($duty, $lastDay)) {
                return AttendanceRecord::query()->forEmployee((int) $employee->getKey())
                    ->checkOuts()->accepted()->onDate($duty->shiftDate())->exists();
            }
        }

        return false;
    }

    private function includes(Duty $duty, string $date): bool
    {
        return in_array($date, array_column($duty->shifts, 'date'), true);
    }
}
