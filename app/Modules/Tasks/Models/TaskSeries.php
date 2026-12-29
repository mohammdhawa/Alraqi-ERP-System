<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\SeriesStopReason;
use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Enums\TaskPriority;
use App\Shared\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * A recurring task (tasks design §5.7, §8): the fields of a task, a weekly or
 * monthly schedule, and how far it has been generated. Its files are stored
 * once and shown on every occurrence (owner, Q9). Stopped, never deleted; the
 * unit is the assignee's when it was created and decides who sees it (E9).
 *
 * @property int $id
 * @property string $title
 * @property TaskPriority $priority
 * @property bool $requires_attachment
 * @property int $assigned_by
 * @property int $assignee_id
 * @property ?int $department_id
 * @property array<int, int> $collaborator_ids
 * @property TaskFrequency $frequency
 * @property ?int $weekday
 * @property ?int $day_of_month
 * @property Carbon $starts_on
 * @property ?Carbon $ends_on
 * @property ?Carbon $last_generated_due
 * @property ?Carbon $stopped_at
 * @property ?SeriesStopReason $stop_reason
 */
class TaskSeries extends Model
{
    protected $table = 'task_series';

    protected $fillable = [
        'title', 'description', 'priority', 'requires_attachment', 'assigned_by', 'assignee_id',
        'department_id', 'collaborator_ids', 'frequency', 'weekday', 'day_of_month', 'starts_on',
        'ends_on', 'last_generated_due', 'stopped_at', 'stopped_by', 'stop_reason',
    ];

    /**
     * Read-side facts `TaskSeriesService::decorate()` computes once for a
     * page, never stored: the next due date, the collaborators' stubs and,
     * for the caller, what they may do.
     */
    public ?string $nextDue = null;

    /** @var array<int, array<string, mixed>>|null */
    public ?array $collaboratorStubs = null;

    /** @var array<string, bool>|null */
    public ?array $abilities = null;

    protected $attributes = [
        'priority'            => 2,
        'requires_attachment' => false,
        'collaborator_ids'    => '[]',
    ];

    protected function casts(): array
    {
        return [
            'priority'            => TaskPriority::class,
            'frequency'           => TaskFrequency::class,
            'stop_reason'         => SeriesStopReason::class,
            'requires_attachment' => 'boolean',
            'collaborator_ids'    => 'array',
            'weekday'             => 'integer',
            'day_of_month'        => 'integer',
            'starts_on'           => 'date:Y-m-d',
            'ends_on'             => 'date:Y-m-d',
            'last_generated_due'  => 'date:Y-m-d',
            'stopped_at'          => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assigned_by')->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'assignee_id')->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function stopper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stopped_by');
    }

    /** @return HasMany<Task, $this> */
    public function occurrences(): HasMany
    {
        return $this->hasMany(Task::class, 'series_id')->orderBy('original_due_date');
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    public function isStopped(): bool
    {
        return $this->stopped_at !== null;
    }
}
