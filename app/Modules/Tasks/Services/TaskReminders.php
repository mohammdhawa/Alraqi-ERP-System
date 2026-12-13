<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The 08:00 run (tasks design §11). To each assignee who works today: a
 * reminder per task due on their next working day (plan D7) and one digest
 * of their overdue tasks (D6) — nothing on a day off. Whatever the day, a
 * task whose reviewer has changed since it was last known (§4, Q2) tells its
 * new reviewer, once (D5).
 */
final class TaskReminders
{
    public function __construct(
        private readonly TaskCalendar $calendar,
        private readonly TaskPeople $people,
        private readonly TaskNotifier $notifier,
    ) {}

    /**
     * @return array{due_tomorrow: int, overdue: int, review_passed: int} notifications sent
     */
    public function run(string $today): array
    {
        return [...$this->remindAssignees($today), 'review_passed' => $this->passReviews()];
    }

    /**
     * @return array{due_tomorrow: int, overdue: int}
     */
    private function remindAssignees(string $today): array
    {
        $counts = ['due_tomorrow' => 0, 'overdue' => 0];
        $horizon = CarbonImmutable::parse($today)->addDays(TaskCalendar::MAX_DAYS)->toDateString();

        $open = Task::query()
            ->whereIn('status', [TaskStatus::New->value, TaskStatus::InProgress->value])
            ->whereDate('due_date', '<=', $horizon)
            ->orderBy('id')
            ->get();

        $assignees = $open->pluck('assignee_id')->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all();
        $working = array_keys(array_filter($this->calendar->workingOn($assignees, $today)));
        $tasks = $open->filter(static fn (Task $task): bool => in_array((int) $task->assignee_id, $working, true))->values();
        $dues = $this->calendar->effectiveDues($tasks);

        foreach ($tasks->groupBy('assignee_id') as $assigneeId => $theirs) {
            $next = $this->calendar->nextWorkingDay((int) $assigneeId, $today);
            $overdue = 0;

            foreach ($theirs as $task) {
                $due = $dues[$task->id]->date;

                if ($due === $next) {
                    $this->notifier->dueTomorrow($task);
                    $counts['due_tomorrow']++;
                }

                if ($today > $due) {
                    $overdue++;
                }
            }

            if ($overdue > 0) {
                $this->notifier->overdueDigest((int) $assigneeId, $overdue);
                $counts['overdue']++;
            }
        }

        return $counts;
    }

    private function passReviews(): int
    {
        $sent = 0;

        Task::query()
            ->whereIn('status', [TaskStatus::New->value, TaskStatus::InProgress->value, TaskStatus::Submitted->value])
            ->chunkById(500, function ($tasks) use (&$sent): void {
                $reviewers = $this->people->reviewersOf($tasks);
                $known = TaskEvent::query()
                    ->whereIn('task_id', $tasks->modelKeys())
                    ->where('type', TaskEventType::ReviewPassed->value)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('task_id');

                foreach ($tasks as $task) {
                    $reviewer = $reviewers[$task->id] ?? null;
                    $last = (int) ($known[$task->id]->data['reviewer_id'] ?? $task->assigned_by);

                    if ($reviewer === null || (int) $reviewer->getKey() === $last) {
                        continue;
                    }

                    DB::transaction(static fn () => $task->record(TaskEventType::ReviewPassed, null, [
                        'from_id'     => $last,
                        'reviewer_id' => (int) $reviewer->getKey(),
                    ]));
                    $this->notifier->reviewPassed($task, $reviewer);
                    $sent++;
                }
            });

        return $sent;
    }
}
