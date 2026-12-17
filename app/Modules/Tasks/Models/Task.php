<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskPriority;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Support\EffectiveDue;
use App\Shared\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A task: a manager gives one employee a piece of work with a due date (tasks
 * design §5.1, §6). The unit is the assignee's at assignment and stays with the
 * task (§4, Q4). Not under the model-level audit: `task_events` is its record
 * (§5.6; plan D10), and the request audit logs every call.
 *
 * @property int $id
 * @property string $title
 * @property TaskStatus $status
 * @property TaskPriority $priority
 * @property int $assigned_by
 * @property int $assignee_id
 * @property ?int $department_id
 * @property Carbon $due_date
 * @property Carbon $original_due_date
 * @property ?Carbon $done_on
 * @property bool $requires_attachment
 * @property ?Carbon $seen_at
 * @property ?Carbon $locked_at
 * @property ?Carbon $locked_due
 * @property ?string $locked_outcome
 */
class Task extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'title', 'description', 'priority', 'status', 'assigned_by', 'assignee_id', 'department_id',
        'due_date', 'original_due_date', 'requires_attachment', 'series_id', 'improvement_plan_id', 'seen_at', 'started_at', 'done_on',
        'done_at', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'locked_at', 'locked_due', 'locked_outcome',
    ];

    /**
     * Read-side facts a page computes once for all its rows (`TaskQueries::
     * decorate()`), never stored: the effective due date (§7), its judgement,
     * the reviewer (§4) and, on one task, the caller's abilities.
     */
    public ?EffectiveDue $effectiveDue = null;

    public ?string $timeliness = null;

    public ?Employee $resolvedReviewer = null;

    /** @var array<string, bool>|null */
    public ?array $abilities = null;

    protected $attributes = [
        'priority'            => 2,
        'status'              => 1,
        'requires_attachment' => false,
    ];

    protected function casts(): array
    {
        return [
            'status'              => TaskStatus::class,
            'priority'            => TaskPriority::class,
            'due_date'            => 'date:Y-m-d',
            'original_due_date'   => 'date:Y-m-d',
            'done_on'             => 'date:Y-m-d',
            'requires_attachment' => 'boolean',
            'seen_at'             => 'datetime',
            'started_at'          => 'datetime',
            'done_at'             => 'datetime',
            'cancelled_at'        => 'datetime',
            'locked_at'           => 'datetime',
            'locked_due'          => 'date:Y-m-d',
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
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return HasMany<TaskSubmission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(TaskSubmission::class)->orderBy('id');
    }

    /** @return HasMany<TaskExtension, $this> */
    public function extensions(): HasMany
    {
        return $this->hasMany(TaskExtension::class)->orderBy('id');
    }

    /** @return HasMany<TaskCollaborator, $this> */
    public function collaborators(): HasMany
    {
        return $this->hasMany(TaskCollaborator::class)->orderBy('id');
    }

    /** @return HasMany<TaskComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(TaskComment::class)->orderBy('id');
    }

    /** @return HasMany<TaskEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TaskEvent::class)->orderBy('id');
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** Still being worked or reviewed: new, in progress or submitted. */
    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /** The evaluation approved its period (§9.3): nothing changes any more. */
    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * The series this task is an occurrence of (§8), or null.
     *
     * @return BelongsTo<TaskSeries, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(TaskSeries::class, 'series_id');
    }

    /**
     * The improvement plan it was given in (evaluation design §11.4), or null.
     *
     * @return BelongsTo<ImprovementPlan, $this>
     */
    public function improvementPlan(): BelongsTo
    {
        return $this->belongsTo(ImprovementPlan::class, 'improvement_plan_id');
    }

    /**
     * The assignee has seen it: their first open, or their first act on it
     * (start, submit, an extension request, a comment). Once, atomically;
     * from then on it is cancelled, not deleted (T17). Call it inside the
     * act's transaction.
     */
    public function markSeen(User $by): void
    {
        $marked = self::query()->whereKey($this->getKey())->whereNull('seen_at')->update(['seen_at' => now()]);

        if ($marked === 1) {
            $this->seen_at = now();
            $this->record(TaskEventType::Seen, $by);
        }
    }

    /**
     * Add an entry to the activity log.
     *
     * @param  array<string, mixed>  $data
     */
    public function record(TaskEventType $type, ?User $actor, array $data = []): TaskEvent
    {
        return $this->events()->create([
            'actor_id' => $actor?->getKey(),
            'type'     => $type,
            'data'     => $data === [] ? null : $data,
        ]);
    }
}
