<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One party's score for one criterion. Written by `EntryService`, and by
 * `ReviewRequests` when a review changes it.
 *
 * NO HasAuditLog, deliberately: the audit log's readers may not see a score
 * or its reason (evaluation design §10).
 *
 * @property Criterion $criterion
 * @property EvaluationPart $part
 * @property ?int $proposed
 * @property ?int $score
 * @property bool $not_available
 * @property ?string $reason
 * @property ?array<string, mixed> $figures what the proposal was read from, as submitted
 */
class PerformanceScore extends Model
{
    protected $fillable = ['evaluation_id', 'criterion', 'part', 'proposed', 'score', 'not_available', 'reason', 'figures', 'entered_by'];

    protected $attributes = ['not_available' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'criterion'     => Criterion::class,
            'part'          => EvaluationPart::class,
            'proposed'      => 'integer',
            'score'         => 'integer',
            'not_available' => 'boolean',
            'figures'       => 'array',
        ];
    }

    /** @return BelongsTo<PerformanceEvaluation, $this> */
    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(PerformanceEvaluation::class, 'evaluation_id');
    }
}
