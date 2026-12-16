<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One person's evaluation in one cycle. Created by `CycleStart` alone.
 *
 * NO HasAuditLog, deliberately: this row will hold scores, which the audit
 * log's readers may not see (evaluation design §10). Its history is its own
 * event log, with the piece that enters scores.
 *
 * @property EvaluationStatus $status
 * @property ?NotIssuedReason $not_issued_reason
 * @property Carbon $employed_from
 * @property Carbon $employed_to
 */
class PerformanceEvaluation extends Model
{
    protected $fillable = [
        'cycle_id', 'employee_id', 'department_id', 'division_id', 'job_title_id', 'evaluator_id', 'template_version_id',
        'status', 'not_issued_reason', 'employed_from', 'employed_to', 'scheduled_days', 'leave_days', 'work_share', 'status_since',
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
            'status_since'      => 'datetime',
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

    /** @return BelongsTo<PerformanceTemplateVersion, $this> */
    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(PerformanceTemplateVersion::class, 'template_version_id');
    }
}
