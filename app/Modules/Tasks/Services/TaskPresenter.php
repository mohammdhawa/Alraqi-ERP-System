<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Resources\TaskDetailResource;

/**
 * What every task endpoint answers with: the task opened for this caller,
 * and the one visibility check they all share (§4).
 */
final class TaskPresenter
{
    public const CANNOT_SEE = 'لا يمكنك الاطلاع على هذه المهمة.';

    public function __construct(
        private readonly TaskPeople $people,
        private readonly TaskQueries $queries,
        private readonly TaskAbilities $abilities,
    ) {}

    /**
     * Who sees it (TaskPeople::visibleTo), and whoever reviews it now: when
     * review has passed to the assignee's current manager (§4, Q2), they may
     * be outside the task's unit and must still open what they review.
     */
    public function assertVisible(Task $task, User $user): void
    {
        if ($this->people->visibleTo($user)->whereKey($task->getKey())->exists()) {
            return;
        }

        $reviewer = $this->people->reviewerOf($task);

        if ($reviewer === null || $user->employee_id === null || (int) $reviewer->getKey() !== (int) $user->employee_id) {
            throw TaskException::forbidden(self::CANNOT_SEE);
        }
    }

    public function detail(Task $task, User $user): TaskDetailResource
    {
        $task = $task->fresh() ?? $task;
        $task->load(TaskDetailResource::RELATIONS);
        $this->queries->decorate(collect([$task]));
        $task->resolvedReviewer = $this->people->reviewerOf($task);
        $task->abilities = $this->abilities->for($task, $user, $task->resolvedReviewer);

        return new TaskDetailResource($task);
    }
}
