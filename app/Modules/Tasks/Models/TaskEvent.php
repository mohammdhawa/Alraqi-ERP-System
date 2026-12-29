<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Tasks\Enums\TaskEventType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of a task's activity log (tasks design §5.6). Written once:
 * `created_at` only. A null actor is the system (the daily command).
 *
 * @property int $task_id
 * @property ?int $actor_id
 * @property TaskEventType $type
 * @property ?array<string, mixed> $data
 */
class TaskEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['task_id', 'actor_id', 'type', 'data'];

    protected function casts(): array
    {
        return [
            'type' => TaskEventType::class,
            'data' => 'array',
        ];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
