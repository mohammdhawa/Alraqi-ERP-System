<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\JobTitle;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PerformanceEventType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One person's evaluation in one cycle. Created by `CycleStart` alone.
 *
 * NO HasAuditLog, deliberately: this row holds a result, which the audit
 * log's readers may not see (evaluation design §10). Its history is its own
 * event log, `events()`.
 *
 * @property EvaluationStatus $status
 * @property ?NotIssuedReason $not_issued_reason
 * @property bool $as_manager counted in the unit they managed
 * @property Carbon $employed_from
 * @property Carbon $employed_to
 * @property bool $whole HR's manager's own: the manager's part is all of it
 * @property ?int $manager_submitted_by an employee, as `hr_submitted_by`
 * @property ?Carbon $manager_submitted_at
 * @property ?int $hr_submitted_by
 * @property ?Carbon $hr_submitted_at
 * @property ?int $weights_scored
 * @property ?string $result one decimal, stored when the last part comes in
 * @property ?Band $band
 */
class PerformanceEvaluation extends Model
{
    protected $fillable = [
        'cycle_id', 'employee_id', 'department_id', 'as_manager', 'division_id', 'job_title_id', 'evaluator_id', 'template_version_id',
        'status', 'not_issued_reason', 'employed_from', 'employed_to', 'scheduled_days', 'leave_days', 'work_share', 'status_since', 'entry_due_on', 'supplementary',
        'whole', 'manager_submitted_by', 'manager_submitted_at', 'hr_submitted_by', 'hr_submitted_at', 'training_need',
        'weights_scored', 'result', 'band',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status'            => EvaluationStatus::class,
            'not_issued_reason' => NotIssuedReason::class,
            'as_manager'        => 'boolean',
            'employed_from'     => 'date:Y-m-d',
            'employed_to'       => 'date:Y-m-d',
            'scheduled_days'    => 'integer',
            'leave_days'        => 'integer',
            'work_share'        => 'decimal:2',
            'status_since'         => 'datetime',
            'entry_due_on'         => 'date:Y-m-d',
            'supplementary'        => 'boolean',
            'whole'                => 'boolean',
            'manager_submitted_at' => 'datetime',
            'hr_submitted_at'      => 'datetime',
            'weights_scored'       => 'integer',
            'result'               => 'decimal:1',
            'band'                 => Band::class,
        ];
    }

    /** @return BelongsTo<PerformanceCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(PerformanceCycle::class, 'cycle_id');
    }

    /** @return BelongsTo<Employee, $this> whoever left since included */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<Department, $this> the unit they count in, dissolved since or not */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    /** @return BelongsTo<Department, $this> the إدارة whose batch it is in, dissolved since or not */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'division_id')->withTrashed();
    }

    /** @return BelongsTo<JobTitle, $this> */
    public function jobTitle(): BelongsTo
    {
        return $this->belongsTo(JobTitle::class)->withTrashed();
    }

    /** @return BelongsTo<PerformanceTemplateVersion, $this> */
    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(PerformanceTemplateVersion::class, 'template_version_id');
    }

    /** @return HasMany<PerformanceScore, $this> */
    public function scores(): HasMany
    {
        return $this->hasMany(PerformanceScore::class, 'evaluation_id')->orderBy('criterion');
    }

    /** @return HasMany<PerformanceEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(PerformanceEvent::class, 'evaluation_id')->orderBy('id');
    }

    /** @return HasMany<PerformanceEvaluationVersion, $this> newest first */
    public function versions(): HasMany
    {
        return $this->hasMany(PerformanceEvaluationVersion::class, 'evaluation_id')->orderByDesc('number');
    }

    /** @return HasOne<PerformanceEvaluationVersion, $this> */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(PerformanceEvaluationVersion::class, 'evaluation_id')->ofMany('number', 'max');
    }

    /** @return HasOne<ReviewRequest, $this> one at most, ever */
    public function reviewRequest(): HasOne
    {
        return $this->hasOne(ReviewRequest::class, 'evaluation_id');
    }

    /**
     * The result that stands: what everyone off the route reads, while it is
     * worked on again too (evaluation design §11.6). None once withdrawn.
     */
    public function standing(): ?PerformanceEvaluationVersion
    {
        return $this->currentVersion?->withdrawn_at === null ? $this->currentVersion : null;
    }

    /**
     * Those with a result that stands, as `standing()` says one by one.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithStanding(Builder $query): void
    {
        $query->whereHas('currentVersion', static fn (Builder $version) => $version->whereNull('withdrawn_at'));
    }

    /**
     * Those with something for whoever is off the route: a result that
     * stands, or none issued — and one not issued stays so to them while it is
     * worked on again.
     *
     * @param  Builder<self>  $query
     */
    public function scopeConcluded(Builder $query): void
    {
        $query->where(static fn (Builder $any) => $any->where('status', EvaluationStatus::NotIssued)
            ->orWhere(static fn (Builder $published) => $published->withStanding())
            ->orWhereHas('events', static fn (Builder $event) => $event->where('type', PerformanceEventType::Reopened)));
    }

    public function isSubmitted(EvaluationPart $part): bool
    {
        return $this->submittedAt($part) !== null;
    }

    public function submittedAt(EvaluationPart $part): ?Carbon
    {
        return $this->getAttribute($part->key().'_submitted_at');
    }

    /** @return ?int the employee who submitted it */
    public function submittedBy(EvaluationPart $part): ?int
    {
        $id = $this->getAttribute($part->key().'_submitted_by');

        return $id === null ? null : (int) $id;
    }

    /** @param  array<string, mixed>  $data */
    public function record(PerformanceEventType $type, ?User $actor, array $data = []): PerformanceEvent
    {
        return $this->events()->create(['actor_id' => $actor?->getKey(), 'type' => $type, 'data' => $data === [] ? null : $data]);
    }
}
