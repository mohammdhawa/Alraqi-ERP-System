<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Services;

use App\Modules\Attendance\Contracts\ExpectedShifts;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Attendance\Support\Duty;
use App\Modules\Attendance\Support\ExpectedShift;
use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Enums\WorkScheduleKind;
use App\Modules\Scheduling\Models\EmployeeWorkSchedule;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Models\Shift;
use App\Modules\Scheduling\Models\ShiftChange;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Models\WorkScheduleDay;
use App\Modules\Scheduling\Support\RunLimit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Attendance's ExpectedShifts, from the Scheduling tables (work shifts spec §4).
 *
 * A person's shift on a date: HR's one-off change on it; else, on an official
 * holiday, nothing if the schedule in force observes holidays (tasks design
 * §10); else the span in force on it, else the default schedule (config
 * attendance.default_schedule). Weekly positions are the weekday; a
 * cycle's are counted from the span's cycle_start_date, wrapping in both
 * directions. Duties join back-to-back shifts, at most three.
 *
 * BATCH. shiftsFor() loads every span of the ids that touches the range,
 * with their schedules, days and shifts, their changes (piece 2) and the
 * range's holidays, in six queries, and resolves the
 * rest in memory (spec §4.4).
 *
 * A SCHEDULE'S SHIFT ON A DATE IS BUILT ONCE PER CALL and shared by everyone
 * on it: an ExpectedShift is immutable, and a year of a whole company is a few
 * hundred different ones, not one per person per day. `$built` is that memo.
 * It is passed along, never kept on the instance: a swap or an HR change
 * writes and reads again in one transaction, and must read what it wrote.
 *
 * @phpstan-type Span array{from: string, to: ?string, schedule: WorkSchedule, cycleStart: ?string, key: string}
 */
class ScheduleResolver implements ExpectedShifts
{
    /** How far back to look for the start of the duty holding a date. */
    private const LOOKBACK_DAYS = 6;

    /** The source of a day an official holiday took (tasks design §10). */
    public const HOLIDAY = 'holiday';

    private ?WorkSchedule $default = null;

    public function __construct(private readonly AttendanceCalendar $calendar) {}

    public function shiftsFor(array $employeeIds, string $from, string $to): array
    {
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        $spans = $this->spansFor($ids, $from, $to);
        $changes = $this->changesFor($ids, $from, $to);
        $holidays = OfficialHoliday::datesBetween($from, $to);
        $days = $this->daysOf($from, $to);

        $out = $built = [];
        foreach ($ids as $id) {
            $out[$id] = $this->shiftsOf($spans[$id] ?? [], $changes[$id] ?? [], $holidays, $days, $built);
        }

        return $out;
    }

    public function holidaysFor(array $employeeIds, string $from, string $to): array
    {
        // Most ranges hold no holiday: the reports call this on every batch,
        // so a resolver pass of its own is paid only when there is one.
        if (OfficialHoliday::datesBetween($from, $to) === []) {
            return array_fill_keys(array_values(array_unique(array_map('intval', $employeeIds))), []);
        }

        $out = [];
        foreach ($this->calendarFor($employeeIds, $from, $to) as $id => $days) {
            $out[$id] = [];
            foreach ($days as $day) {
                if ($day['holiday'] !== null) {
                    $out[$id][$day['date']] = $day['holiday'];
                }
            }
        }

        return $out;
    }

    /**
     * One person's shifts as shiftsFor() gives them, with $overrides applied
     * over the stored changes — a trial before anything is written (piece 2:
     * HR's changes, an exchange's plan). An override is source `change`.
     *
     * @param  array<string, ?int>  $overrides  date → shift id, or null for a day off
     * @return array<string, ExpectedShift>
     */
    public function shiftsWith(Employee $employee, string $from, string $to, array $overrides): array
    {
        $id = (int) $employee->getKey();
        $changes = $this->changesFor([$id], $from, $to)[$id] ?? [];

        $shifts = Shift::withTrashed()->with('rules')->whereIn('id', array_filter($overrides, static fn (?int $s): bool => $s !== null))->get()->keyBy('id');
        foreach ($overrides as $date => $shiftId) {
            $changes[$date] = ['shift' => $shiftId === null ? null : $shifts->get($shiftId), 'source' => 'change'];
        }

        $built = [];

        return $this->shiftsOf($this->spansFor([$id], $from, $to)[$id] ?? [], $changes, OfficialHoliday::datesBetween($from, $to), $this->daysOf($from, $to), $built);
    }

    /**
     * Why $overrides would leave the person more than six back-to-back
     * shifts (spec §4.2), or null. Resolved from six days before the earliest
     * override to six days after the latest.
     *
     * @param  array<string, ?int>  $overrides
     */
    public function runViolation(Employee $employee, array $overrides): ?string
    {
        if ($overrides === []) {
            return null;
        }

        $dates = array_keys($overrides);
        sort($dates);
        $timezone = $this->calendar->timezone();
        $from = CarbonImmutable::parse($dates[0], $timezone)->subDays(RunLimit::MAX)->toDateString();
        $to = CarbonImmutable::parse($dates[array_key_last($dates)], $timezone)->addDays(RunLimit::MAX)->toDateString();

        $longest = RunLimit::longest(array_values($this->shiftsWith($employee, $from, $to, $overrides)));

        return $longest > RunLimit::MAX ? RunLimit::MESSAGE : null;
    }

    /**
     * Why the person's stored shifts around [$from, $to] hold a run longer
     * than six, or null — for a removal (an HR change deleted, an exchange
     * cancelled), checked after the delete inside its transaction (final
     * review I1).
     */
    public function runViolationAround(Employee $employee, string $from, string $to): ?string
    {
        $timezone = $this->calendar->timezone();
        $longest = RunLimit::longest(array_values($this->shiftsWith(
            $employee,
            CarbonImmutable::parse($from, $timezone)->subDays(RunLimit::MAX)->toDateString(),
            CarbonImmutable::parse($to, $timezone)->addDays(RunLimit::MAX)->toDateString(),
            [],
        )));

        return $longest > RunLimit::MAX ? RunLimit::MESSAGE : null;
    }

    /**
     * The calendar view (GET /api/scheduling/calendar): every date, with its
     * shift or null for a day off, where it came from, and the official
     * holiday's name when one took the day (source `holiday`).
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, list<array{date: string, shift: ?ExpectedShift, source: string, holiday: ?string}>>
     */
    public function calendarFor(array $employeeIds, string $from, string $to): array
    {
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        $spans = $this->spansFor($ids, $from, $to);
        $changes = $this->changesFor($ids, $from, $to);
        $holidays = OfficialHoliday::datesBetween($from, $to);
        $days = $this->daysOf($from, $to);

        $out = $built = [];
        foreach ($ids as $id) {
            $out[$id] = [];
            foreach ($days as $date => $day) {
                [$shift, $source] = $this->resolve($spans[$id] ?? [], $changes[$id] ?? [], $holidays, $date, $day, $built);
                $out[$id][] = ['date' => $date, 'shift' => $shift, 'source' => $source, 'holiday' => $source === self::HOLIDAY ? $holidays[$date] : null];
            }
        }

        return $out;
    }

    public function dutiesHolding(Employee $employee, CarbonInterface $moment): array
    {
        $at = CarbonImmutable::instance($moment)->setTimezone($this->calendar->timezone());

        $holding = array_values(array_filter(
            $this->dutiesAround($employee, $at->subDays(self::LOOKBACK_DAYS)->toDateString(), $at->addDay()->toDateString()),
            static fn (Duty $duty): bool => $duty->holds($at),
        ));
        usort($holding, static fn (Duty $a, Duty $b): int => $a->startsAt() <=> $b->startsAt());

        return $holding;
    }

    public function dutyOn(Employee $employee, string $shiftDate): ?Duty
    {
        $date = CarbonImmutable::parse($shiftDate, $this->calendar->timezone());

        foreach ($this->dutiesAround($employee, $date->subDays(self::LOOKBACK_DAYS)->toDateString(), $date->addDays(Duty::MAX_SHIFTS)->toDateString()) as $duty) {
            if ($duty->shiftDate() === $shiftDate) {
                return $duty;
            }
        }

        return null;
    }

    public function workingDaysBetween(Employee $employee, string $from, string $to): int
    {
        if ($from > $to) {
            return 0;
        }

        return count($this->shiftsFor([(int) $employee->getKey()], $from, $to)[(int) $employee->getKey()]);
    }

    /** @return list<Duty> */
    private function dutiesAround(Employee $employee, string $from, string $to): array
    {
        return Duty::runs(array_values($this->shiftsFor([(int) $employee->getKey()], $from, $to)[(int) $employee->getKey()]));
    }

    /** @return array<string, CarbonImmutable> every date of the inclusive range → its start */
    private function daysOf(string $from, string $to): array
    {
        $days = [];
        $timezone = $this->calendar->timezone();
        for ($day = CarbonImmutable::parse($from, $timezone), $last = CarbonImmutable::parse($to, $timezone); $day->lte($last); $day = $day->addDay()) {
            $days[$day->toDateString()] = $day;
        }

        return $days;
    }

    /**
     * @param  list<Span>  $spans
     * @param  array<string, array{shift: ?Shift, source: string}>  $changes  date → the person's change
     * @param  array<string, string>  $holidays  date → the official holiday's name
     * @param  array<string, CarbonImmutable>  $days
     * @param  array<string, array<string, ?ExpectedShift>>  $built  this call's shifts: schedule → date → shift
     * @return array<string, ExpectedShift>
     */
    private function shiftsOf(array $spans, array $changes, array $holidays, array $days, array &$built): array
    {
        $out = [];
        foreach ($days as $date => $day) {
            $shift = $this->resolve($spans, $changes, $holidays, $date, $day, $built)[0];
            if ($shift !== null) {
                $out[$date] = $shift;
            }
        }

        return $out;
    }

    /**
     * Step 0 (piece 2, spec §4.1): the person's change on the date, if any —
     * a person called in on a holiday is expected. Then the schedule in force
     * (the assignment, else the default): on an official holiday a schedule
     * that observes holidays gives no shift, source `holiday` (tasks design
     * §10), even where it had none that day anyway.
     *
     * @param  list<Span>  $spans
     * @param  array<string, array{shift: ?Shift, source: string}>  $changes
     * @param  array<string, string>  $holidays
     * @param  array<string, array<string, ?ExpectedShift>>  $built
     * @return array{0: ?ExpectedShift, 1: string} the shift (null: a day off) and its source
     */
    private function resolve(array $spans, array $changes, array $holidays, string $date, CarbonImmutable $day, array &$built): array
    {
        if (array_key_exists($date, $changes)) {
            $change = $changes[$date];

            return [$change['shift'] === null ? null : $this->expected($change['shift'], $day, $change['source']), $change['source']];
        }

        foreach ($spans as $span) {
            if ($span['from'] <= $date && ($span['to'] === null || $span['to'] >= $date)) {
                // Asked of the schedule, so it is never in the memo.
                if (isset($holidays[$date]) && $span['schedule']->observes_holidays) {
                    return [null, self::HOLIDAY];
                }
                // array_key_exists: a day off is a null worth remembering.
                if (! array_key_exists($date, $built[$span['key']] ?? [])) {
                    $built[$span['key']][$date] = $this->fromSchedule($span['schedule'], $day, $span['cycleStart'], 'assignment');
                }

                return [$built[$span['key']][$date], 'assignment'];
            }
        }

        if (isset($holidays[$date]) && $this->defaultSchedule()->observes_holidays) {
            return [null, self::HOLIDAY];
        }

        if (! array_key_exists($date, $built['default'] ?? [])) {
            $built['default'][$date] = $this->fromSchedule($this->defaultSchedule(), $day, null, 'default');
        }

        return [$built['default'][$date], 'default'];
    }

    private function fromSchedule(WorkSchedule $schedule, CarbonImmutable $day, ?string $cycleStart, string $source): ?ExpectedShift
    {
        if ($schedule->kind === WorkScheduleKind::Weekly) {
            $position = $day->dayOfWeek;
        } else {
            $offset = (int) round(CarbonImmutable::parse((string) $cycleStart, $this->calendar->timezone())->diffInDays($day, false));
            $position = (($offset % $schedule->cycle_days) + $schedule->cycle_days) % $schedule->cycle_days;
        }

        $shift = $schedule->days->first(fn (WorkScheduleDay $d): bool => $d->position === $position)?->shift;

        return $shift === null ? null : $this->expected($shift, $day, $source);
    }

    private function expected(Shift $shift, CarbonImmutable $day, string $source): ExpectedShift
    {
        [$hour, $minute] = array_map('intval', explode(':', (string) $shift->starts_at));
        $startsAt = $day->setTime($hour, $minute);

        $date = $day->toDateString();

        return new ExpectedShift($date, $startsAt, $startsAt->addMinutes($shift->duration_minutes), $shift->code, $shift->name, $source, (int) $shift->getKey(), $shift->rulesOn($date));
    }

    /**
     * The changes of every id over the range, in one query (spec §4.1).
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, array{shift: ?Shift, source: string}>>
     */
    private function changesFor(array $ids, string $from, string $to): array
    {
        $out = [];
        foreach (ShiftChange::query()->forEmployees($ids)->between($from, $to)->with('shift.rules')->get() as $change) {
            $out[(int) $change->employee_id][$change->date->toDateString()] = ['shift' => $change->shift, 'source' => $change->origin->source()];
        }

        return $out;
    }

    /**
     * Each person's spans, their dates read once. `key` names what decides a
     * span's shift on a date: its schedule, and where its cycle began.
     *
     * @param  list<int>  $ids
     * @return array<int, list<Span>>
     */
    private function spansFor(array $ids, string $from, string $to): array
    {
        $spans = EmployeeWorkSchedule::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('from_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('to_date')->orWhereDate('to_date', '>=', $from))
            ->with('schedule.days.shift.rules')
            ->get();

        $out = [];
        foreach ($spans as $span) {
            $cycleStart = $span->cycle_start_date?->toDateString();
            $out[(int) $span->employee_id][] = [
                'from'       => $span->from_date->toDateString(),
                'to'         => $span->to_date?->toDateString(),
                'schedule'   => $span->schedule,
                'cycleStart' => $cycleStart,
                'key'        => $span->schedule->getKey().'@'.$cycleStart,
            ];
        }

        return $out;
    }

    /**
     * The schedule of everyone with none assigned. Missing — an unset or
     * mistyped code, or SchedulingSeeder not run — is a deploy error, and
     * fails loudly rather than quietly leaving everyone without a working day.
     */
    private function defaultSchedule(): WorkSchedule
    {
        if ($this->default === null) {
            $code = (string) config('attendance.default_schedule');
            $this->default = WorkSchedule::query()->where('code', $code)->with('days.shift.rules')->first()
                ?? throw new \RuntimeException("The default work schedule [{$code}] does not exist: set attendance.default_schedule and run SchedulingSeeder.");
        }

        return $this->default;
    }
}
