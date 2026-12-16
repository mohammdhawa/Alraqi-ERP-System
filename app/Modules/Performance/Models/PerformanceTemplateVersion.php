<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Performance\Models\Concerns\TakesEffectByQuarter;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A template's weights from one quarter on (evaluation design §6.1). */
class PerformanceTemplateVersion extends Model
{
    use HasAuditLog;
    use TakesEffectByQuarter;

    protected $fillable = [
        'template_id', 'effective_from', 'weight_1', 'weight_2', 'weight_3', 'weight_4',
        'weight_5', 'weight_6', 'weight_7', 'weight_8', 'created_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return array_fill_keys(array_map(static fn (int $criterion): string => "weight_{$criterion}", range(1, 8)), 'integer');
    }

    /** @return BelongsTo<PerformanceTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(PerformanceTemplate::class, 'template_id');
    }

    /** @return array<int, int> by criterion number */
    public function weights(): array
    {
        $weights = [];
        foreach (range(1, 8) as $criterion) {
            $weights[$criterion] = (int) $this->getAttribute("weight_{$criterion}");
        }

        return $weights;
    }
}
