<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Departments\Models\Department;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Support\Quarter;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One quarter's evaluation (evaluation design §7). No units = the whole
 * company; a chosen unit brings its subtree.
 *
 * @property int $year
 * @property int $quarter
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property CycleStatus $status
 * @property ?int $rule_version_id the rules it was started with
 * @property ?Carbon $entry_started_at
 * @property ?Carbon $entry_due_on
 */
class PerformanceCycle extends Model
{
    use HasAuditLog;

    protected $fillable = ['year', 'quarter', 'starts_on', 'ends_on', 'status', 'rule_version_id', 'entry_started_at', 'entry_due_on', 'created_by'];

    protected $attributes = ['status' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year'             => 'integer',
            'quarter'          => 'integer',
            'starts_on'        => 'date:Y-m-d',
            'ends_on'          => 'date:Y-m-d',
            'status'           => CycleStatus::class,
            'entry_started_at' => 'datetime',
            'entry_due_on'     => 'date:Y-m-d',
        ];
    }

    /**
     * The chosen units, those deleted since included: without them a cycle on
     * one dissolved unit would read as the whole company's.
     *
     * @return BelongsToMany<Department, $this>
     */
    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'performance_cycle_units', 'cycle_id', 'department_id')->withTrashed()->orderBy('departments.id');
    }

    /** @return HasMany<PerformanceEvaluation, $this> */
    public function evaluations(): HasMany
    {
        return $this->hasMany(PerformanceEvaluation::class, 'cycle_id');
    }

    /** @return HasMany<PerformanceCycleExtension, $this> newest first */
    public function extensions(): HasMany
    {
        return $this->hasMany(PerformanceCycleExtension::class, 'cycle_id')->orderByDesc('id');
    }

    /** @return BelongsTo<PerformanceRuleVersion, $this> the rules it was started with; none before */
    public function ruleVersion(): BelongsTo
    {
        return $this->belongsTo(PerformanceRuleVersion::class, 'rule_version_id');
    }

    /** The quarter itself; the `quarter` column holds its number. */
    public function period(): Quarter
    {
        return new Quarter($this->year, $this->quarter);
    }
}
