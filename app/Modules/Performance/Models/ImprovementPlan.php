<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\PlanStatus;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Opened by a result under 50 (evaluation design §11.4). It names no manager:
 * that is whoever manages the employee today (plan H12). It tells of a result,
 * so it is not written to the audit log.
 *
 * @property int $evaluation_id
 * @property int $employee_id
 * @property Carbon $opened_on
 * @property Carbon $ends_on
 * @property PlanStatus $status
 */
class ImprovementPlan extends Model
{
    protected $table = 'performance_improvement_plans';

    protected $fillable = ['evaluation_id', 'employee_id', 'opened_on', 'ends_on', 'status'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['opened_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'status' => PlanStatus::class];
    }

    /** @return BelongsTo<PerformanceEvaluation, $this> */
    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(PerformanceEvaluation::class, 'evaluation_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return HasMany<Task, $this> those that count: a cancelled one leaves the plan empty */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'improvement_plan_id')->where('status', '!=', TaskStatus::Cancelled)->orderBy('due_date')->orderBy('id');
    }
}
