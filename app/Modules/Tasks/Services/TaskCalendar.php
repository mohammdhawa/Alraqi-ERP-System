<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Attendance\Contracts\ApprovedLeave;
use App\Modules\Attendance\Contracts\ExpectedShifts;
use App\Modules\Attendance\Support\LeaveSpan;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Support\EffectiveDue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * On time (tasks design §7, T11). A day is a working day for a person when
 * their schedule expects a shift on it — the resolver already gives none on
 * an official holiday their schedule observes — and no approved leave covers
 * it. Read from Scheduling and Leave on every call, never copied: leave
 * approved or a holiday added after a task was created must still count.
 */
final class TaskCalendar
{
    /** How far a due date may move before it stands (§7 step 3). */
    public const MAX_DAYS = 60;

    public function __construct(
        private readonly ExpectedShifts $shifts,
        private readonly ApprovedLeave $leave,
    ) {}

    /**
     * The effective due date of each task, in one read of each source over
     * every assignee on the page.
     *
     * @param  Collection<int, Task>  $tasks
     * @return array<int, EffectiveDue> keyed by task id
     */
    public function effectiveDues(Collection $tasks): array
    {
        if ($tasks->isEmpty()) {
            return [];
        }

        $dues = $tasks->map(static fn (Task $task): string => $task->due_date->toDateString());
        $from = $dues->min();
        $to = CarbonImmutable::parse($dues->max())->addDays(self::MAX_DAYS)->toDateString();
        $ids = $tasks->pluck('assignee_id')->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all();

        $shifts = $this->shifts->shiftsFor($ids, $from, $to);
        $holidays = $this->shifts->holidaysFor($ids, $from, $to);
        $leave = $this->leaveByEmployee($ids, $from, $to);

        $result = [];

        foreach ($tasks as $task) {
            $id = (int) $task->assignee_id;
            $result[$task->id] = $this->walk(
                $task->due_date->toDateString(),
                fn (string $date): bool => $this->works($shifts[$id] ?? [], $leave[$id] ?? [], $date),
                fn (string $date): array => $this->reasonFor($holidays[$id] ?? [], $leave[$id] ?? [], $date),
            );
        }

        return $result;
    }

    public function effectiveDue(Task $task): EffectiveDue
    {
        return $this->effectiveDues(collect([$task]))[$task->id];
    }

    /**
     * Whether each person works on this date.
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, bool>
     */
    public function workingOn(array $employeeIds, string $date): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $shifts = $this->shifts->shiftsFor($employeeIds, $date, $date);
        $leave = $this->leaveByEmployee($employeeIds, $date, $date);

        $result = [];

        foreach ($employeeIds as $id) {
            $result[(int) $id] = $this->works($shifts[$id] ?? [], $leave[$id] ?? [], $date);
        }

        return $result;
    }

    /** The first working day strictly after `$after`, within the limit. */
    public function nextWorkingDay(int $employeeId, string $after): ?string
    {
        $from = CarbonImmutable::parse($after)->addDay();
        $to = $from->addDays(self::MAX_DAYS - 1)->toDateString();
        $shifts = $this->shifts->shiftsFor([$employeeId], $from->toDateString(), $to)[$employeeId] ?? [];
        $leave = $this->leaveByEmployee([$employeeId], $from->toDateString(), $to)[$employeeId] ?? [];

        for ($day = $from; $day->toDateString() <= $to; $day = $day->addDay()) {
            if ($this->works($shifts, $leave, $day->toDateString())) {
                return $day->toDateString();
            }
        }

        return null;
    }

    /**
     * `on_time` / `late` for a done task, judged by its accepted submission's
     * date (T8); `overdue` for one still new or in progress past its
     * effective due date (plan D6); otherwise null — a submitted task waits on
     * its reviewer, not on its assignee.
     */
    public function timeliness(Task $task, EffectiveDue $due, string $today): ?string
    {
        if ($task->status === TaskStatus::Done && $task->done_on !== null) {
            return $task->done_on->toDateString() <= $due->date ? 'on_time' : 'late';
        }

        if (in_array($task->status, [TaskStatus::New, TaskStatus::InProgress], true) && $today > $due->date) {
            return 'overdue';
        }

        return null;
    }

    /**
     * @param  callable(string): bool  $works
     * @param  callable(string): array{0: string, 1: ?string}  $reason
     */
    private function walk(string $due, callable $works, callable $reason): EffectiveDue
    {
        if ($works($due)) {
            return new EffectiveDue($due, false, null, null);
        }

        $day = CarbonImmutable::parse($due);

        for ($step = 1; $step <= self::MAX_DAYS; $step++) {
            $date = $day->addDays($step)->toDateString();

            if ($works($date)) {
                [$why, $holiday] = $reason($due);

                return new EffectiveDue($date, true, $why, $holiday);
            }
        }

        return new EffectiveDue($due, false, null, null);
    }

    /**
     * @param  array<string, mixed>  $shifts  date → shift
     * @param  array<int, LeaveSpan>  $leave
     */
    private function works(array $shifts, array $leave, string $date): bool
    {
        if (! isset($shifts[$date])) {
            return false;
        }

        foreach ($leave as $span) {
            if ($span->covers($date)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, string>  $holidays  date → name
     * @param  array<int, LeaveSpan>  $leave
     * @return array{0: string, 1: ?string}
     */
    private function reasonFor(array $holidays, array $leave, string $date): array
    {
        if (isset($holidays[$date])) {
            return ['holiday', $holidays[$date]];
        }

        foreach ($leave as $span) {
            if ($span->covers($date)) {
                return ['leave', null];
            }
        }

        return ['day_off', null];
    }

    /**
     * @param  array<int, int>  $employeeIds
     * @return array<int, array<int, LeaveSpan>>
     */
    private function leaveByEmployee(array $employeeIds, string $from, string $to): array
    {
        $byEmployee = [];

        foreach ($this->leave->spans($employeeIds, $from, $to) as $span) {
            $byEmployee[$span->employeeId][] = $span;
        }

        return $byEmployee;
    }
}
