<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Services\EvaluationSteps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of an evaluation's history. Written once: `created_at` only.
 *
 * @property PerformanceEventType $type
 * @property ?array<string, mixed> $data
 */
class PerformanceEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['evaluation_id', 'actor_id', 'type', 'data'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['type' => PerformanceEventType::class, 'data' => 'array'];
    }

    /** The reason given for it, or the step that did not apply; scores are never in it. */
    public function explanation(): ?string
    {
        $reason = $this->data['reason'] ?? null;

        return match ($this->type) {
            PerformanceEventType::NotIssued   => NotIssuedReason::tryFrom((int) $reason)?->label(),
            PerformanceEventType::StepSkipped => ($this->data['step'] ?? null) === EvaluationSteps::REVIEW ? EvaluationStatus::Review->label() : EvaluationStatus::Verification->label(),
            default                           => $reason,
        };
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
