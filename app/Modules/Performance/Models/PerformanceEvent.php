<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\PerformanceEventType;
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

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
