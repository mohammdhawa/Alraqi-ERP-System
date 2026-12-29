<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\SubmissionOutcome;
use App\Shared\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * One hand-in of a task (tasks design §5.2). `submitted_on` is the company
 * date of the hand-in: the date an accepted task is done on (T8). A null
 * outcome is pending.
 *
 * @property int $task_id
 * @property ?SubmissionOutcome $outcome
 * @property Carbon $submitted_on
 */
class TaskSubmission extends Model
{
    protected $fillable = [
        'task_id', 'submitted_by', 'note', 'submitted_at', 'submitted_on',
        'outcome', 'decided_by', 'decided_at', 'return_reason',
    ];

    protected function casts(): array
    {
        return [
            'outcome'      => SubmissionOutcome::class,
            'submitted_at' => 'datetime',
            'submitted_on' => 'date:Y-m-d',
            'decided_at'   => 'datetime',
        ];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'submitted_by')->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'decided_by')->withTrashed();
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }
}
