<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskOutcome;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskLockMark;
use Illuminate\Support\Facades\DB;

/**
 * The lock (tasks design §9.3; plan F5, F6, Q13): when the evaluation
 * approves an employee's period it calls `lockThrough()`, and every task
 * counted up to that date keeps its result for good.
 *
 * A locked task counts by `locked_due`, the date it was counted by at the
 * lock, with `locked_outcome`, its result then (`TaskOutcome::of`). The
 * employee's `TaskLockMark` closes the period: a task left out that later
 * moves back on or before it counts the day after (plan F5). The work on an open one
 * goes on; cancelling, deleting and extending it are refused
 * (`TaskAbilities::assertNotLocked`).
 */
final class TaskLocks
{
    public function __construct(
        private readonly TaskCalendar $calendar,
        private readonly AttendanceCalendar $today,
    ) {}

    /**
     * Lock the employee's counted tasks whose effective due date is on or
     * before `$to` — earlier periods included. Cancelled tasks and tasks
     * not due yet (Q15) are not counted, so not locked. A pending extension
     * is withdrawn: a locked date cannot move, and while it pends the task
     * cannot be reviewed (plan F6). Returns the number locked; a second call
     * locks nothing more.
     */
    public function lockThrough(int $employeeId, string $to): int
    {
        return DB::transaction(function () use ($employeeId, $to): int {
            $tasks = Task::query()
                ->where('assignee_id', $employeeId)
                ->whereNull('locked_at')
                ->where('status', '!=', TaskStatus::Cancelled->value)
                ->where('due_date', '<=', $to)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $effective = $this->calendar->effectiveDues($tasks);
            $mark = TaskLockMark::query()->where('employee_id', $employeeId)->lockForUpdate()->first();
            $today = $this->today->today();
            $count = 0;

            foreach ($tasks as $task) {
                $due = TaskPerformance::countedDue($task, $effective[$task->id], $mark?->locked_through->toDateString());
                $outcome = TaskOutcome::of($task, $due, $today);

                if ($due > $to || ! $outcome->isCounted()) {
                    continue;
                }

                $task->forceFill(['locked_at' => now(), 'locked_due' => $due, 'locked_outcome' => $outcome->value])->save();

                $data = ['through' => $to];
                $pending = $task->extensions()->where('status', ExtensionStatus::Pending->value)->first();

                if ($pending !== null) {
                    $pending->forceFill(['status' => ExtensionStatus::Withdrawn])->save();
                    $data['withdrawn_extension_id'] = $pending->id;
                }

                $task->record(TaskEventType::Locked, null, $data);
                $count++;
            }

            // The period is closed from now on (plan F5): nothing may count on
            // or before this date unless it was locked here.
            if ($mark === null) {
                TaskLockMark::create(['employee_id' => $employeeId, 'locked_through' => $to]);
            } elseif ($mark->locked_through->toDateString() < $to) {
                $mark->update(['locked_through' => $to]);
            }

            return $count;
        });
    }
}
