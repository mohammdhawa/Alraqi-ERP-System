<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Tasks\Services\TaskCalendar;
use Carbon\CarbonImmutable;

/** Which morning a dated message goes: worked out from the dates, nothing stored (plan G15). */
class ReminderDays
{
    public function __construct(private readonly TaskCalendar $calendar) {}

    /** Whether today is their first working day from a date on. */
    public function isFirstFrom(int $employeeId, string $from, string $today): bool
    {
        return $today >= $from && $this->calendar->nextWorkingDay($employeeId, self::before($from, 1)) === $today;
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @return array<int, int> those at work that day
     */
    public function working(array $employeeIds, string $date): array
    {
        $works = $employeeIds === [] ? [] : $this->calendar->workingOn($employeeIds, $date);

        return array_values(array_filter($employeeIds, static fn (int $id): bool => $works[$id]));
    }

    public static function before(string $date, int $days): string
    {
        return CarbonImmutable::parse($date)->subDays($days)->toDateString();
    }
}
