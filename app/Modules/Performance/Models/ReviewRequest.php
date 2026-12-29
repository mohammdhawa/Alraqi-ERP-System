<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\ReviewState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One request to look at a result again, and what was decided (evaluation
 * design §11.3). It holds scores and reasons, so it is not in the audit log.
 *
 * @property int $evaluation_id
 * @property int $version_id the result it is about
 * @property string $reason the employee's
 * @property ReviewState $state
 * @property ?bool $changed
 * @property ?string $decision_reason
 * @property ?list<array{part: string, criterion: int, was: ?int, score: int, reason: string}> $decided_scores
 * @property ?string $decided_result
 * @property ?int $decided_by
 * @property ?Carbon $decided_at
 * @property ?string $sent_back_note
 * @property ?int $confirmed_by
 * @property ?Carbon $closed_at
 */
class ReviewRequest extends Model
{
    protected $table = 'performance_review_requests';

    protected $fillable = [
        'evaluation_id', 'version_id', 'reason', 'state', 'changed', 'decision_reason', 'decided_scores', 'decided_result',
        'decided_by', 'decided_at', 'sent_back_note', 'confirmed_by', 'closed_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'state'          => ReviewState::class,
            'changed'        => 'boolean',
            'decided_scores' => 'array',
            'decided_result' => 'decimal:1',
            'decided_at'     => 'datetime',
            'closed_at'      => 'datetime',
        ];
    }

    /** @return BelongsTo<PerformanceEvaluation, $this> */
    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(PerformanceEvaluation::class, 'evaluation_id');
    }

    /** @return BelongsTo<PerformanceEvaluationVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PerformanceEvaluationVersion::class, 'version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isOpen(): bool
    {
        return $this->state !== ReviewState::Closed;
    }
}
