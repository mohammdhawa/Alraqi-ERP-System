<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Support;

use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Models\TaskSeries;
use Carbon\CarbonImmutable;

/**
 * Which due dates a series has (tasks design §8). Weekly: every date whose
 * weekday is the series' (0 الأحد … 6 السبت, Carbon's `dayOfWeek`; plan
 * E10). Monthly: the day of the month, or the month's last day when the
 * month is shorter. Always within the series' start and end. Dates only: a
 * day the assignee does not work is the effective due date's to move (§7).
 */
final class SeriesSchedule
{
    /** How far ahead an occurrence is made (§8, Q5). */
    private const LEAD = [TaskFrequency::Weekly->value => 6, TaskFrequency::Monthly->value => 7];

    /** The company week starts on Saturday (Carbon's `dayOfWeek` 6). */
    private const WEEK_STARTS = 6;

    /** How far `nextDue` looks: a monthly series' next date is at most a month away. */
    private const HORIZON_DAYS = 400;

    /**
     * @return array<int, string> ascending, `Y-m-d`
     */
    public function dueDates(TaskSeries $series, string $from, string $to): array
    {
        $low = max($from, $series->starts_on->toDateString());
        $high = $series->ends_on === null ? $to : min($to, $series->ends_on->toDateString());

        if ($low > $high) {
            return [];
        }

        return $series->frequency === TaskFrequency::Weekly
            ? $this->weekly((int) $series->weekday, $low, $high)
            : $this->monthly((int) $series->day_of_month, $low, $high);
    }

    public function leadDays(TaskFrequency $frequency): int
    {
        return self::LEAD[$frequency->value];
    }

    /**
     * The first due date not generated yet, or null when the series is
     * stopped or has ended.
     */
    public function nextDue(TaskSeries $series): ?string
    {
        if ($series->isStopped()) {
            return null;
        }

        $from = $this->earliest($series);
        $to = CarbonImmutable::parse($from)->addDays(self::HORIZON_DAYS)->toDateString();

        return $this->dueDates($series, $from, $to)[0] ?? null;
    }

    /**
     * The first date a new occurrence may fall on: the start, or — once one
     * was made (or skipped) — the first day of the week or month after the
     * one that holds it, by the series' current frequency (owner,
     * 2026-12-16). So a changed weekday or day never gives two occurrences
     * in one period. The week is the company's, Saturday to Friday.
     */
    public function earliest(TaskSeries $series): string
    {
        $last = $series->last_generated_due?->toImmutable();

        if ($last === null) {
            return $series->starts_on->toDateString();
        }

        $next = $series->frequency === TaskFrequency::Weekly
            ? $last->subDays(($last->dayOfWeek - self::WEEK_STARTS + 7) % 7)->addWeek()
            : $last->startOfMonth()->addMonthNoOverflow();

        return max($next->toDateString(), $series->starts_on->toDateString());
    }

    /**
     * @return array<int, string>
     */
    private function weekly(int $weekday, string $low, string $high): array
    {
        $day = CarbonImmutable::parse($low);
        $day = $day->addDays(($weekday - $day->dayOfWeek + 7) % 7);
        $dates = [];

        for (; $day->toDateString() <= $high; $day = $day->addWeek()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * @return array<int, string>
     */
    private function monthly(int $dayOfMonth, string $low, string $high): array
    {
        $month = CarbonImmutable::parse($low)->startOfMonth();
        $last = CarbonImmutable::parse($high)->startOfMonth();
        $dates = [];

        for (; $month->lessThanOrEqualTo($last); $month = $month->addMonthNoOverflow()) {
            $date = $month->setDay(min($dayOfMonth, $month->daysInMonth))->toDateString();

            if ($date >= $low && $date <= $high) {
                $dates[] = $date;
            }
        }

        return $dates;
    }
}
