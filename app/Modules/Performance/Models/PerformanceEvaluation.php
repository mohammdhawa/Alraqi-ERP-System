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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
        'cycle_id', 'employee_id', 'department_id', 'division_id', 'job_title_id', 'evaluator_id', 'template_version_id',
        'status', 'not_issued_reason', 'employed_from', 'employed_to', 'scheduled_days', 'leave_days', 'work_share', 'status_since',
        'whole', 'manager_submitted_by', 'manager_submitted_at', 'hr_submitted_by', 'hr_submitted_at', 'training_need',
        'weights_scored', 'result', 'band',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status'            => EvaluationStatus::class,
            'not_issued_reason' => NotIssuedReason::class,
            'employed_from'     => 'date:Y-m-d',
            'employed_to'       => 'date:Y-m-d',
            'scheduled_days'    => 'integer',
            'leave_days'        => 'integer',
            'work_share'        => 'decimal:2',
            'status_since'         => 'datetime',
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
