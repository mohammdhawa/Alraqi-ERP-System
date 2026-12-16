<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Enums\AttendanceDayState;
use App\Modules\Attendance\Services\AttendanceDays;
use App\Modules\Attendance\Support\DayFacts;
use App\Modules\Performance\Support\CyclePerson;
use App\Modules\Performance\Support\Quarter;
use App\Modules\Performance\Support\QuarterFigures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** The people's days in a quarter, as attendance reads them (evaluation design §7.2). */
class QuarterDays
{
    /** People read at once: a quarter of days each. */
    private const CHUNK = 50;

    /** A whole company takes several seconds; the stock 30 is too near (as the employee import). */
    private const TIME_LIMIT_SECONDS = 600;

    public function __construct(private readonly AttendanceDays $days) {}

    /**
     * @param  Collection<int, CyclePerson>  $people
     * @return array<int, QuarterFigures> by employee id
     */
    public function for(Collection $people, Quarter $quarter): array
    {
        set_time_limit(self::TIME_LIMIT_SECONDS);
        $figures = [];

        foreach ($people->chunk(self::CHUNK) as $chunk) {
            $days = $this->days->for($chunk->map(static fn (CyclePerson $person) => $person->employee)->values(), $quarter->startsOn(), $quarter->endsOn());

            foreach ($chunk as $person) {
                $figures[$person->employee->id] = $this->figures($person, $days[$person->employee->id] ?? [], $quarter->days());
            }
        }

        return $figures;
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
            // The days of one duty share its check-in.
            if ($day->state === AttendanceDayState::MissingCheckout && $day->in !== null) {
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
