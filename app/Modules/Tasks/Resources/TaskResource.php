<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Resources;

use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\PlanStatus;
use App\Modules\Tasks\Models\Task;
use App\Shared\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One task as a list row (tasks design §13). The effective due date and its
 * judgement come from `TaskQueries::decorate()`, done once for the page.
 *
 * @mixin Task
 */
class TaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Task $task */
        $task = $this->resource;

        return [
            'id'                    => $task->id,
            'title'                 => $task->title,
            'priority'              => ['value' => $task->priority->value, 'label' => $task->priority->label()],
            'status'                => ['value' => $task->status->value, 'label' => $task->status->label()],
            'assignee'              => EmployeeStub::from($task->assignee),
            'assigner'              => EmployeeStub::from($task->assigner),
            'department'            => $task->department === null ? null : ['id' => $task->department->id, 'name' => $task->department->name],
            'due_date'              => $task->due_date->toDateString(),
            'original_due_date'     => $task->original_due_date->toDateString(),
            'effective_due'         => $task->effectiveDue?->toArray(),
            'timeliness'            => $task->timeliness,
            'requires_attachment'   => $task->requires_attachment,
            'series_id'             => $task->series_id,
            'improvement_plan'      => self::plan($task, $request),
            'returns_count'         => (int) ($task->returns_count ?? 0),
            'has_pending_extension' => (bool) ($task->has_pending_extension ?? false),
            'created_at'            => $task->created_at?->toIso8601String(),
        ];
    }

    /**
     * The improvement plan it is in, while it stands. Collaborators come from
     * any unit, and are not told a colleague has one.
     *
     * @return array{id: int, label: string}|null
     */
    private static function plan(Task $task, Request $request): ?array
    {
        $plan = $task->improvement_plan_id === null ? null : $task->improvementPlan;

        return $plan === null || $plan->status === PlanStatus::Cancelled || $task->collaborators->contains('employee_id', $request->user()?->employee_id)
            ? null : ['id' => $plan->id, 'label' => 'ضمن خطة التحسين'];
    }

    /**
     * Files of a task, a submission or a comment, each with the task-scoped
     * address it downloads from.
     *
     * @param  Collection<int, Attachment>  $attachments
     * @return array<int, array<string, mixed>>
     */
    public static function files(Collection $attachments, int $taskId): array
    {
        return $attachments->map(static fn (Attachment $attachment): array => [
            'id'            => $attachment->id,
            'original_name' => $attachment->original_name,
            'mime_type'     => $attachment->mime_type,
            'size'          => $attachment->size,
            'is_image'      => str_starts_with((string) $attachment->mime_type, 'image/'),
            'download_url'  => "/api/tasks/{$taskId}/attachments/{$attachment->id}",
        ])->values()->all();
    }
}
