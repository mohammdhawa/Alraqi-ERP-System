<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

use App\Modules\Tasks\Models\Task;

/**
 * A task's result in a period (tasks design §9.1; plan F1). One rule for every
 * reader — the evaluation's summary and evidence, the lock, HR's statistics.
 */
enum TaskOutcome: string
{
    case OnTime = 'on_time';
    case Late = 'late';
    case NotDone = 'not_done';
    case Upcoming = 'upcoming';
    case Cancelled = 'cancelled';

    /**
     * The task judged against `$due` (its counted due date) on `$today`:
     *
     * 1. Cancelled → out of every count.
     * 2. Locked → the result stored at the lock (Q13), whatever happened
     *    after. Stored, not re-derived from `done_at` and `locked_at`: an
     *    accept waiting on the lock's row lock may stamp the same second.
     * 3. Done → on time when done on or before the due date (T8), else late.
     * 4. Past its due date and not done → not done.
     * 5. Otherwise it is not due yet (Q15): the due date itself is still a
     *    day to do it on.
     */
    public static function of(Task $task, string $due, string $today): self
    {
        if ($task->status === TaskStatus::Cancelled) {
            return self::Cancelled;
        }

        if ($task->locked_at !== null) {
            return self::tryFrom((string) $task->locked_outcome) ?? self::NotDone;
        }

        if ($task->status === TaskStatus::Done && $task->done_on !== null) {
            return $task->done_on->toDateString() <= $due ? self::OnTime : self::Late;
        }

        return $due < $today ? self::NotDone : self::Upcoming;
    }

    /** On time, late or not done: in the period's count. */
    public function isCounted(): bool
    {
        return in_array($this, [self::OnTime, self::Late, self::NotDone], true);
    }
}
