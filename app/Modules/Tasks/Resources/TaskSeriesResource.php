<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Resources;

use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Tasks\Models\TaskSeries;
use App\Shared\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One recurring task (tasks design §8, §13). `next_due`, the collaborators
 * and the abilities come from `TaskSeriesService::decorate()`. `state` is
 * `stopped`, `ended` (not stopped, no date left) or `active`.
 *
 * @mixin TaskSeries
 */
class TaskSeriesResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TaskSeries $series */
        $series = $this->resource;

        return [
            'id'                  => $series->id,
            'title'               => $series->title,
            'description'         => $series->description,
            'priority'            => ['value' => $series->priority->value, 'label' => $series->priority->label()],
            'requires_attachment' => $series->requires_attachment,
            'assigner'            => EmployeeStub::from($series->assigner),
            'assignee'            => EmployeeStub::from($series->assignee),
            'department'          => $series->department === null ? null : ['id' => $series->department->id, 'name' => $series->department->name],
            'collaborators'       => $series->collaboratorStubs ?? [],
            'frequency'           => ['value' => $series->frequency->value, 'label' => $series->frequency->label()],
            'weekday'             => $series->weekday,
            'day_of_month'        => $series->day_of_month,
            'starts_on'           => $series->starts_on->toDateString(),
            'ends_on'             => $series->ends_on?->toDateString(),
            'last_generated_due'  => $series->last_generated_due?->toDateString(),
            'next_due'            => $series->nextDue,
            'state'               => self::state($series),
            'stopped_at'          => $series->stopped_at?->toIso8601String(),
            'stopped_by'          => EmployeeStub::from($series->stopper?->employee),
            'stop_reason'         => $series->stop_reason === null ? null : ['value' => $series->stop_reason->value, 'label' => $series->stop_reason->label()],
            'occurrences_count'   => (int) ($series->occurrences_count ?? 0),
            'attachments'         => self::files($series->attachments, (int) $series->id),
            'abilities'           => $series->abilities,
            'created_at'          => $series->created_at?->toIso8601String(),
        ];
    }

    /** `stopped`, `ended` or `active`; `nextDue` must be set. */
    public static function state(TaskSeries $series): string
    {
        return match (true) {
            $series->isStopped()     => 'stopped',
            $series->nextDue === null => 'ended',
            default                  => 'active',
        };
    }

    /**
     * @param  Collection<int, Attachment>  $attachments
     * @return array<int, array<string, mixed>>
     */
    public static function files(Collection $attachments, int $seriesId): array
    {
        return $attachments->map(static fn (Attachment $attachment): array => [
            'id'            => $attachment->id,
            'original_name' => $attachment->original_name,
            'mime_type'     => $attachment->mime_type,
            'size'          => $attachment->size,
            'is_image'      => str_starts_with((string) $attachment->mime_type, 'image/'),
            'download_url'  => "/api/tasks/series/{$seriesId}/attachments/{$attachment->id}",
        ])->values()->all();
    }
}
