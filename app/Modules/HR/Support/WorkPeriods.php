<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Support\Carbon;

/**
 * When someone worked here (end-of-service design §10, §12). A closed record
 * of leaving is a finished period; the present one is the employee's hire date
 * to their last day. Nothing else puts the two together.
 *
 * For someone who has left, the last closed record IS the present period.
 */
final class WorkPeriods
{
    /** @param  non-empty-list<WorkPeriod>  $periods  oldest first, the present one last */
    private function __construct(private readonly array $periods, private readonly bool $isGone) {}

    /** Reads `pastPeriods`: load it with the employees when there are many. */
    public static function of(Employee $employee): self
    {
        $periods = $employee->pastPeriods->map(static fn (EmployeeSeparation $record): WorkPeriod => new WorkPeriod(
            $record->starts_on?->toDateString(),
            $record->last_day->toDateString(),
            $record,
        ))->values()->all();
        $hasLeft = $employee->status === EmployeeStatus::Terminated;

        if (! $hasLeft || $periods === []) {
            $periods[] = new WorkPeriod($employee->hire_date?->toDateString(), $employee->termination_date?->toDateString());
        }

        return new self($periods, $hasLeft || $employee->trashed());
    }

    /** @return non-empty-list<WorkPeriod> */
    public function all(): array
    {
        return $this->periods;
    }

    /** The last day before the present period; null in a first one. */
    public function previousEnd(): ?string
    {
        return ($this->periods[count($this->periods) - 2] ?? null)?->to;
    }

    /** When they came back after this record; null while they have not. */
    public function after(EmployeeSeparation $record): ?string
    {
        foreach ($this->periods as $at => $period) {
            if ($period->record?->is($record)) {
                return ($this->periods[$at + 1] ?? null)?->from;
            }
        }

        return null;
    }

    /**
     * The first day of the period a record is about. Written on it at its
     * closing; until then, and for one that came to nothing, it is the last
     * period that had begun by its last day.
     */
    public function startOf(EmployeeSeparation $record): ?string
    {
        if ($record->starts_on !== null) {
            return $record->starts_on->toDateString();
        }
        $lastDay = $record->last_day->toDateString();
        $current = $this->periods[0];
        foreach (array_slice($this->periods, 1) as $next) {
            // A return whose day nobody wrote down was after the period before it.
            if ($next->from === null ? $current->to >= $lastDay : $next->from > $lastDay) {
                break;
            }
            $current = $next;
        }

        return $current->from;
    }

    /**
     * What they worked of a range: its first and last day, and how many days
     * of it were in a period.
     *
     * @return array{from: string, to: string, days: int}|null
     */
    public function within(string $from, string $to): ?array
    {
        $within = null;

        foreach ($this->periods as $period) {
            if ($this->isGone && $period->to === null) {
                continue;   // they left or were deleted, and nothing says when they last worked
            }
            $first = max($from, $period->from ?? $from);
            $last = min($to, $period->to ?? $to);

            if ($first <= $last) {
                $within = [
                    'from' => $within['from'] ?? $first,
                    'to'   => $last,
                    'days' => ($within['days'] ?? 0) + (int) Carbon::parse($first)->diffInDays(Carbon::parse($last)) + 1,
                ];
            }
        }

        return $within;
    }

    /**
     * The days between their periods, both ends included, for those who have any.
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, list<array{from: string, to: string}>> by employee id
     */
    public static function gapsOf(array $employeeIds): array
    {
        $gaps = [];
        $left = Employee::withTrashed()->whereKey($employeeIds)->whereHas('pastPeriods')->with('pastPeriods')->get();

        foreach ($left as $employee) {
            $periods = self::of($employee)->all();

            foreach (array_slice($periods, 1) as $at => $next) {
                if ($next->from === null) {
                    continue;
                }
                $gap = [
                    'from' => Carbon::parse($periods[$at]->to)->addDay()->toDateString(),
                    'to'   => Carbon::parse($next->from)->subDay()->toDateString(),
                ];
                if ($gap['from'] <= $gap['to']) {
                    $gaps[(int) $employee->getKey()][] = $gap;
                }
            }
        }

        return $gaps;
    }

    /** @param  list<array{from: string, to: string}>  $gaps  one person's */
    public static function inGap(array $gaps, string $date): bool
    {
        foreach ($gaps as $gap) {
            if ($gap['from'] <= $date && $date <= $gap['to']) {
                return true;
            }
        }

        return false;
    }
}
