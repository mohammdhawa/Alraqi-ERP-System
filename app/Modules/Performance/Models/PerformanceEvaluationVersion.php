<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\VersionOrigin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One approved result of an evaluation, whole (evaluation design §11.6). It
 * holds scores and reasons, so it is not written to the audit log.
 *
 * @property int $number
 * @property VersionOrigin $origin
 * @property int $weights_scored
 * @property string $result
 * @property Band $band
 * @property array<string, mixed> $snapshot as `EvaluationDetail` made it
 * @property Carbon $approved_at
 * @property ?Carbon $acknowledged_at
 * @property ?Carbon $withdrawn_at by a later closing as not issued
 */
class PerformanceEvaluationVersion extends Model
{
    public $timestamps = false;

    protected $fillable = ['evaluation_id', 'number', 'origin', 'weights_scored', 'result', 'band', 'snapshot', 'approved_by', 'approved_at', 'acknowledged_at', 'withdrawn_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'number'          => 'integer',
            'origin'          => VersionOrigin::class,
            'weights_scored'  => 'integer',
            'result'          => 'decimal:1',
            'band'            => Band::class,
            'snapshot'        => 'array',
            'approved_at'     => 'datetime',
            'acknowledged_at' => 'datetime',
            'withdrawn_at'    => 'datetime',
        ];
    }

    /** @return BelongsTo<PerformanceEvaluation, $this> */
    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(PerformanceEvaluation::class, 'evaluation_id');
    }
}
