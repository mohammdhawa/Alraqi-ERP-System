<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Enums\AttendanceDayState;
use App\Modules\Attendance\Services\AttendanceDays;
use App\Modules\Attendance\Support\DayFacts;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\AttendanceFigures;
use App\Modules\Performance\Support\CyclePerson;
use App\Modules\Performance\Support\Quarter;
use App\Modules\Performance\Support\QuarterFigures;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Collection;

/** The people's days in a quarter, as attendance reads them (evaluation design §7.2). */
class QuarterDays
{
    /** People read at once: a quarter of days each. */
    private const CHUNK = 50;

    /** A whole company takes several seconds; the stock 30 is too near (as the employee import). */
    private const TIME_LIMIT_SECONDS = 600;

    public function __construct(private readonly AttendanceDays $attendance) {}

    /**
     * @param  Collection<int, CyclePerson>  $people
     * @return array<int, QuarterFigures> by employee id
     */
    public function for(Collection $people, Quarter $quarter): array
    {
        $figures = [];
        $byEmployee = $people->keyBy(static fn (CyclePerson $person): int => $person->employee->id);

        foreach ($this->days($people->map(static fn (CyclePerson $person): Employee => $person->employee), $quarter) as $employeeId => $days) {
            $figures[$employeeId] = $this->figures($byEmployee[$employeeId], $days, $quarter->days());
        }

        return $figures;
    }

    /**
     * What criterion 01 reads (§8.1), each person's own days only.
     *
     * @param  Collection<int, PerformanceEvaluation>  $evaluations  with their cycle and employee
     * @return array<int, AttendanceFigures> by evaluation id
     */
    public function attendanceOf(Collection $evaluations): array
    {
        $figures = [];

        foreach ($evaluations->groupBy('cycle_id') as $ofCycle) {
            $byEmployee = $ofCycle->keyBy('employee_id');
            $active = User::query()->whereIn('employee_id', $byEmployee->keys())->where('is_active', true)->pluck('employee_id')->flip();

            foreach ($this->days($byEmployee->map(static fn (PerformanceEvaluation $evaluation): Employee => $evaluation->employee), $ofCycle->first()->cycle->period()) as $employeeId => $days) {
                $evaluation = $byEmployee[$employeeId];
                $figures[$evaluation->id] = $this->attendance(
                    $days,
                    $evaluation->employed_from->toDateString(),
                    $evaluation->employed_to->toDateString(),
                    $active->has($employeeId),
                );
            }
        }

        return $figures;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return Generator<int, array<string, DayFacts>> employee id → the quarter's days by date
     */
    private function days(Collection $employees, Quarter $quarter): Generator
    {
        set_time_limit(self::TIME_LIMIT_SECONDS);

        foreach ($employees->chunk(self::CHUNK) as $chunk) {
            $days = $this->attendance->for($chunk->values(), $quarter->startsOn(), $quarter->endsOn());

            foreach ($chunk as $employee) {
                yield $employee->id => $days[$employee->id] ?? [];
            }
        }
    }

    /** @param  array<string, DayFacts>  $days */
    private function attendance(array $days, string $from, string $to, bool $active): AttendanceFigures
    {
        $count = ['absent' => 0, 'late' => 0, 'early' => 0, 'missing_checkout' => 0];
        $named = $open = [];
        $recorded = false;
        $note = static function (string $date, string $kind, ?int $minutes = null) use (&$count, &$named): void {
            $count[$kind]++;
            $named[] = ['date' => $date, 'kind' => $kind, 'minutes' => $minutes];
        };

        foreach ($days as $date => $day) {
            if ($date < $from || $date > $to) {
                continue;
            }
            $recorded = $recorded || $day->in !== null;

            if (in_array($day->state, [AttendanceDayState::Absent, AttendanceDayState::Rejected], true)) {
                $note($date, 'absent');
            }
            // Leave or an excuse covers a day they came to anyway (plan G2),
            // and on a day off they owed nothing.
            if ($day->span !== null || $day->in === null || ! $day->working()) {
                continue;
            }
            if ($day->lateMinutes() > 0) {
                $note($date, 'late', $day->lateMinutes());
            }
            if ($day->earlyDepartureMinutes() > 0) {
                $note($date, 'early', $day->earlyDepartureMinutes());
            }
            // Once a duty, whose days share its check-in, and in the period
            // it began in (plan G3).
            if ($day->state === AttendanceDayState::MissingCheckout && ! isset($open[$day->in->id]) && $day->in->shift_date->toDateString() >= $from) {
                $open[$day->in->id] = true;
                $note($date, 'missing_checkout');
            }
        }

        return new AttendanceFigures($count['absent'], $count['late'], $count['early'], $count['missing_checkout'], $active || $recorded, $named);
    }

    /** @param  array<string, DayFacts>  $days  by date, for the whole quarter */
    private function figures(CyclePerson $person, array $days, int $quarterDays): QuarterFigures
    {
        $scheduled = $leave = 0;
        $open = [];

        foreach ($days as $date => $day) {
            // Attendance does not know the hire date: it reads the days before
            // it as absences.
            if ($date < $person->from || $date > $person->to) {
                continue;
            }
            if ($day->working()) {
                $scheduled++;
                $leave += in_array($day->state, [AttendanceDayState::OnLeave, AttendanceDayState::Excused], true) ? 1 : 0;
            }
            // The days of one duty share its check-in. A day off is no duty.
            if ($day->working() && $day->state === AttendanceDayState::MissingCheckout && $day->in !== null) {
                $open[$day->in->id] = true;
            }
        }

        return new QuarterFigures(
            scheduled: $scheduled,
            leave: $leave,
            employedDays: (int) CarbonImmutable::parse($person->from)->diffInDays(CarbonImmutable::parse($person->to)) + 1,
            quarterDays: $quarterDays,
            missingCheckouts: count($open),
        );
    }
}
