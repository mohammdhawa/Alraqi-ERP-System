<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSeries;
use App\Shared\Support\NotificationEventCatalogue as Events;
use Illuminate\Database\Eloquent\Model;

/**
 * Every notification of the tasks module (tasks design §11), one method per
 * event. Recipients are employees; the notification goes to their account,
 * and an inactive account or a person without one receives nothing
 * (NotificationService's rule). The title is the type's catalogue label; the
 * body names the task.
 */
final class TaskNotifier
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function assigned(Task $task): void
    {
        $this->send([$task->assignee_id], Events::TASK_ASSIGNED, $task->title.' — الموعد '.$task->due_date->toDateString(), $task);
    }

    /**
     * @param  array<int, int>  $employeeIds
     */
    public function collaboratorsAdded(Task $task, array $employeeIds): void
    {
        $this->send($employeeIds, Events::TASK_COLLABORATOR_ADDED, $task->title, $task);
    }

    /** To the assignee and the collaborators, with the reason. */
    public function cancelled(Task $task): void
    {
        $this->send(
            [$task->assignee_id, ...$task->collaborators()->pluck('employee_id')->all()],
            Events::TASK_CANCELLED,
            $task->title.' — السبب: '.$task->cancellation_reason,
            $task,
        );
    }

    /** To whoever reviews it now (§4). */
    public function submitted(Task $task, ?Employee $reviewer): void
    {
        $this->send([$reviewer?->getKey()], Events::TASK_SUBMITTED, $task->title, $task);
    }

    public function accepted(Task $task): void
    {
        $this->send([$task->assignee_id], Events::TASK_ACCEPTED, $task->title, $task);
    }

    public function returned(Task $task, string $reason): void
    {
        $this->send([$task->assignee_id], Events::TASK_RETURNED, $task->title.' — السبب: '.$reason, $task);
    }

    public function extensionRequested(Task $task, ?Employee $reviewer): void
    {
        $this->send([$reviewer?->getKey()], Events::TASK_EXTENSION_REQUESTED, $task->title, $task);
    }

    public function extensionDecided(Task $task, ExtensionStatus $outcome): void
    {
        $this->send([$task->assignee_id], Events::TASK_EXTENSION_DECIDED, $task->title.' — '.$outcome->label(), $task);
    }

    /**
     * To every party but its author, the comment's start as the body.
     *
     * @param  array<int, int>  $employeeIds
     */
    public function commented(Task $task, array $employeeIds, string $body): void
    {
        $this->send($employeeIds, Events::TASK_COMMENTED, $task->title.': '.mb_substr($body, 0, 100), $task);
    }

    public function dueTomorrow(Task $task): void
    {
        $this->send([$task->assignee_id], Events::TASK_DUE_TOMORROW, $task->title, $task);
    }

    /** One a day per person, pointing at no single task. */
    public function overdueDigest(int $employeeId, int $count): void
    {
        $this->send([$employeeId], Events::TASK_OVERDUE_DIGEST, "لديك {$count} مهام متأخرة.", null);
    }

    public function reviewPassed(Task $task, Employee $reviewer): void
    {
        $this->send([$reviewer->getKey()], Events::TASK_REVIEW_PASSED, $task->title, $task);
    }

    /** To the assigner, when the series stopped itself (§8, §11). */
    public function seriesStopped(TaskSeries $series): void
    {
        $this->send([$series->assigned_by], Events::TASK_SERIES_STOPPED, $series->title.' — '.$series->stop_reason?->label(), $series);
    }

    /**
     * @param  array<int, int|null>  $employeeIds
     */
    private function send(array $employeeIds, string $type, string $body, ?Model $reference): void
    {
        $employeeIds = array_values(array_unique(array_filter($employeeIds)));

        if ($employeeIds === []) {
            return;
        }

        $users = User::query()->whereIn('employee_id', $employeeIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $this->notifications->sendToUsers($users, (string) Events::labelOf($type), $body, $type, $reference);
    }
}
