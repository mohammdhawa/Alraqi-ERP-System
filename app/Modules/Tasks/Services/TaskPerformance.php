<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Support\WorkPeriods;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\SubmissionOutcome;
use App\Modules\Tasks\Enums\TaskOutcome;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskExtension;
use App\Modules\Tasks\Models\TaskLockMark;
use App\Modules\Tasks\Support\EffectiveDue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the evaluation reads (tasks design §9): the one entry point, so the
 * evaluation never reads the tasks tables itself.
 *
 * A task belongs to a period when its COUNTED due date falls in it: the
 * effective due date (§7), computed on every read — or, once the evaluation
 * locked it, the date stored at the lock (plan F2). Its result there is
 * `TaskOutcome::of()`, the same rule the lock and HR's statistics read.
 */
final class TaskPerformance
{
    /** Counted tasks before an employee's criterion applies (T4). */
    public const MIN_COUNTED = 3;

    public function __construct(
        private readonly TaskCalendar $calendar,
        private readonly AttendanceCalendar $today,
    ) {}

    /**
     * One row per employee given, in the order given; zeros for one with no
     * task in the period (§9.1; plan F3).
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, array{counted: int, on_time: int, late: int, not_done: int, pending_review: int, upcoming: int, cancelled_excluded: int, returns: int, extensions_approved: int, ratio: ?float, applicable: bool}>
     */
    public function summarise(array $employeeIds, string $from, string $to): array
    {
        $rows = [];

        foreach ($employeeIds as $id) {
            $rows[(int) $id] = self::emptyRow();
        }

        foreach ($this->periodTasks($employeeIds, $from, $to) as $entry) {
            $task = $entry['task'];
            $row = &$rows[(int) $task->assignee_id];

            match ($entry['outcome']) {
                TaskOutcome::OnTime => $row['on_time']++,
                TaskOutcome::Late => $row['late']++,
                TaskOutcome::NotDone => $row['not_done']++,
                TaskOutcome::Upcoming => $row['upcoming']++,
                TaskOutcome::Cancelled => $row['cancelled_excluded']++,
            };

            if ($entry['outcome']->isCounted()) {
                $row['counted']++;
                $row['returns'] += (int) $task->getAttribute('returns_count');
                $row['extensions_approved'] += (int) $task->getAttribute('extensions_approved_count');

                if ($entry['outcome'] === TaskOutcome::NotDone && $task->status === TaskStatus::Submitted) {
                    $row['pending_review']++;
                }
            }

            unset($row);
        }

        foreach ($rows as $id => $row) {
            $rows[$id]['ratio'] = self::ratio($row['on_time'], $row['late'], $row['counted']);
            $rows[$id]['applicable'] = $row['counted'] >= self::MIN_COUNTED;
        }

        return $rows;
    }

    /**
     * The counted tasks behind one employee's summary (§9.2; plan F4), by
     * counted due date: why the proposed score is what it is. Returns are
     * also the evidence for quality (criterion 04, T12).
     *
     * @return array<int, array<string, mixed>>
     */
    public function evidence(int $employeeId, string $from, string $to): array
    {
        $entries = array_filter(
            $this->periodTasks([$employeeId], $from, $to, static fn (Builder $query) => $query->with('extensions')),
            static fn (array $entry): bool => $entry['outcome']->isCounted(),
        );

        usort($entries, static fn (array $a, array $b): int => [$a['due'], $a['task']->id] <=> [$b['due'], $b['task']->id]);

        return array_map(static function (array $entry): array {
            $task = $entry['task'];

            return [
                'id'                => $task->id,
                'title'             => $task->title,
                'status'            => $task->status->value,
                'status_label'      => $task->status->label(),
                'due_date'          => $task->due_date->toDateString(),
                'original_due_date' => $task->original_due_date->toDateString(),
                'effective_due'     => $entry['effective']->toArray(),
                'counted_due'       => $entry['due'],
                'done_on'           => $task->done_on?->toDateString(),
                'outcome'           => $entry['outcome']->value,
                'pending_review'    => $entry['outcome'] === TaskOutcome::NotDone && $task->status === TaskStatus::Submitted,
                'locked'            => $task->isLocked(),
                'returns'           => (int) $task->getAttribute('returns_count'),
                'extensions'        => $task->extensions->map(static fn (TaskExtension $extension): array => [
                    'from_due_date'      => $extension->from_due_date->toDateString(),
                    'requested_due_date' => $extension->requested_due_date->toDateString(),
                    'status'             => $extension->status->value,
                    'status_label'       => $extension->status->label(),
                    'reason'             => $extension->reason,
                    'decision_note'      => $extension->decision_note,
                    'decided_at'         => $extension->decided_at?->toIso8601String(),
                ])->all(),
            ];
        }, $entries);
    }

    /**
     * The date a task counts by (plan F2, F5): the one stored at its lock;
     * otherwise its effective due date — but never on or before the date its
     * assignee's tasks were last locked through. An approved period is closed:
     * a task that moves back into one (a holiday or an excuse removed) counts
     * the day after it, in the next open period.
     */
    public static function countedDue(Task $task, EffectiveDue $effective, ?string $lockedThrough): string
    {
        if ($task->locked_due !== null) {
            return $task->locked_due->toDateString();
        }

        if ($lockedThrough !== null && $effective->date <= $lockedThrough) {
            return CarbonImmutable::parse($lockedThrough)->addDay()->toDateString();
        }

        return $effective->date;
    }

    /**
     * The date each employee's tasks were last locked through.
     *
     * @param  array<int, int>  $employeeIds
     * @return array<int, string> keyed by employee id
     */
    public static function lockMarks(array $employeeIds): array
    {
        return TaskLockMark::query()
            ->whereIn('employee_id', $employeeIds)
            ->get()
            ->mapWithKeys(static fn (TaskLockMark $mark): array => [(int) $mark->employee_id => $mark->locked_through->toDateString()])
            ->all();
    }

    /** `(on_time + 0.5 × late) / counted` (T14.1), unrounded; null when nothing is counted. */
    public static function ratio(int $onTime, int $late, int $counted): ?float
    {
        return $counted === 0 ? null : ($onTime + 0.5 * $late) / $counted;
    }

    /**
     * @return array{counted: int, on_time: int, late: int, not_done: int, pending_review: int, upcoming: int, cancelled_excluded: int, returns: int, extensions_approved: int, ratio: ?float, applicable: bool}
     */
    private static function emptyRow(): array
    {
        return [
            'counted'             => 0,
            'on_time'             => 0,
            'late'                => 0,
            'not_done'            => 0,
            'pending_review'      => 0,
            'upcoming'            => 0,
            'cancelled_excluded'  => 0,
            'returns'             => 0,
            'extensions_approved' => 0,
            'ratio'               => null,
            'applicable'          => false,
        ];
    }

    /**
     * The tasks of these employees whose counted due date falls in
     * `[from, to]`, each with that date, its live effective due date and its
     * outcome. Deleted tasks are not here; cancelled ones are, as such. One
     * that counts on a day between two periods of work is nobody's.
     *
     * A due date moves at most `TaskCalendar::MAX_DAYS` forward, so a task
     * due that long before the period may still fall in it.
     *
     * @param  array<int, int>  $employeeIds
     * @param  callable(Builder<Task>): void|null  $with
     * @return array<int, array{task: Task, due: string, effective: EffectiveDue, outcome: TaskOutcome}>
     */
    private function periodTasks(array $employeeIds, string $from, string $to, ?callable $with = null): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $query = Task::query()
            ->whereIn('assignee_id', $employeeIds)
            ->whereBetween('due_date', [CarbonImmutable::parse($from)->subDays(TaskCalendar::MAX_DAYS)->toDateString(), $to])
            ->withCount([
                'submissions as returns_count'            => static fn (Builder $q) => $q->where('outcome', SubmissionOutcome::Returned->value),
                'extensions as extensions_approved_count' => static fn (Builder $q) => $q->where('status', ExtensionStatus::Approved->value),
            ])
            ->orderBy('id');

        if ($with !== null) {
            $with($query);
        }

        $tasks = $query->get();
        $effective = $this->calendar->effectiveDues($tasks);
        $marks = self::lockMarks($employeeIds);
        $gaps = WorkPeriods::gapsOf($employeeIds);
        $today = $this->today->today();
        $result = [];

        foreach ($tasks as $task) {
            $due = self::countedDue($task, $effective[$task->id], $marks[(int) $task->assignee_id] ?? null);

            if ($due < $from || $due > $to || WorkPeriods::inGap($gaps[(int) $task->assignee_id] ?? [], $due)) {
                continue;
            }

            $result[] = [
                'task'      => $task,
                'due'       => $due,
                'effective' => $effective[$task->id],
                'outcome'   => TaskOutcome::of($task, $due, $today),
            ];
        }

        return $result;
    }
}
