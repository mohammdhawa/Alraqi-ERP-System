<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Resources;

use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskCollaborator;
use App\Modules\Tasks\Models\TaskEvent;
use App\Modules\Tasks\Models\TaskExtension;
use App\Modules\Tasks\Models\TaskSeries;
use App\Modules\Tasks\Models\TaskSubmission;
use App\Modules\Tasks\Support\SeriesSchedule;
use Illuminate\Http\Request;

/**
 * One task opened (tasks design §13): the row, plus its files, collaborators,
 * submissions, extensions, activity log, reviewer and what the caller may do.
 * Whoever hands a task here loads `RELATIONS` and decorates it first.
 *
 * @mixin Task
 */
class TaskDetailResource extends TaskResource
{
    public const RELATIONS = [
        'attachments', 'collaborators.employee', 'submissions.attachments', 'submissions.submitter',
        'submissions.decider', 'extensions.requester', 'extensions.decider', 'events.actor.employee',
        'series.attachments',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Task $task */
        $task = $this->resource;

        return [
            ...parent::toArray($request),
            'description'         => $task->description,
            'attachments'         => self::files($task->attachments->concat($task->series?->attachments ?? []), $task->id),
            'series'              => self::series($task->series),
            'collaborators'       => $task->collaborators->map(static fn (TaskCollaborator $c): ?array => EmployeeStub::from($c->employee))->values()->all(),
            'submissions'         => $task->submissions->map(static fn (TaskSubmission $s): array => [
                'id'            => $s->id,
                'submitted_by'  => EmployeeStub::from($s->submitter),
                'note'          => $s->note,
                'submitted_at'  => $s->submitted_at?->toIso8601String(),
                'submitted_on'  => $s->submitted_on->toDateString(),
                'outcome'       => $s->outcome === null ? null : ['value' => $s->outcome->value, 'label' => $s->outcome->label()],
                'decided_by'    => EmployeeStub::from($s->decider),
                'decided_at'    => $s->decided_at?->toIso8601String(),
                'return_reason' => $s->return_reason,
                'attachments'   => self::files($s->attachments, $task->id),
            ])->values()->all(),
            'extensions'          => $task->extensions->map(static fn (TaskExtension $e): array => [
                'id'                 => $e->id,
                'requested_by'       => EmployeeStub::from($e->requester),
                'from_due_date'      => $e->from_due_date->toDateString(),
                'requested_due_date' => $e->requested_due_date->toDateString(),
                'reason'             => $e->reason,
                'status'             => ['value' => $e->status->value, 'label' => $e->status->label()],
                'decided_by'         => EmployeeStub::from($e->decider),
                'decided_at'         => $e->decided_at?->toIso8601String(),
                'decision_note'      => $e->decision_note,
            ])->values()->all(),
            'events'              => $task->events->map(static fn (TaskEvent $e): array => [
                'type'       => $e->type->value,
                'label'      => $e->type->label(),
                'actor'      => $e->actor === null ? null : ($e->actor->employee?->full_name ?? $e->actor->email),
                'data'       => $e->data,
                'created_at' => $e->created_at?->toIso8601String(),
            ])->values()->all(),
            'reviewer'            => EmployeeStub::from($task->resolvedReviewer),
            'seen_at'             => $task->seen_at?->toIso8601String(),
            'started_at'          => $task->started_at?->toIso8601String(),
            'done_on'             => $task->done_on?->toDateString(),
            'done_at'             => $task->done_at?->toIso8601String(),
            'cancelled_at'        => $task->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $task->cancellation_reason,
            'locked_at'           => $task->locked_at?->toIso8601String(),
            'abilities'           => $task->abilities ?? [],
        ];
    }

    /**
     * The series an occurrence came from (§8): enough to name it and link
     * to it. Its files are listed with the task's own (Q9).
     *
     * @return array<string, mixed>|null
     */
    private static function series(?TaskSeries $series): ?array
    {
        if ($series === null) {
            return null;
        }

        $series->nextDue = app(SeriesSchedule::class)->nextDue($series);

        return [
            'id'        => $series->id,
            'title'     => $series->title,
            'frequency' => ['value' => $series->frequency->value, 'label' => $series->frequency->label()],
            'state'     => TaskSeriesResource::state($series),
        ];
    }
}
