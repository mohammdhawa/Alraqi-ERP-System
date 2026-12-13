<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Modules\HR\Models\Employee;
use App\Shared\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * One entry of a task's thread (tasks design §5.5): part of the record, so
 * never edited and never deleted.
 *
 * @property int $task_id
 * @property int $author_id
 * @property string $body
 */
class TaskComment extends Model
{
    protected $fillable = ['task_id', 'author_id', 'body'];

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'author_id')->withTrashed();
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }
}
