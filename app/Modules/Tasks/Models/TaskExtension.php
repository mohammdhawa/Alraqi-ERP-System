<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\ExtensionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The assignee's request for a later due date (tasks design §5.3, T10).
 *
 * @property int $task_id
 * @property ExtensionStatus $status
 * @property Carbon $from_due_date
 * @property Carbon $requested_due_date
 */
class TaskExtension extends Model
{
    protected $fillable = [
        'task_id', 'requested_by', 'from_due_date', 'requested_due_date', 'reason',
        'status', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected $attributes = ['status' => 1];

    protected function casts(): array
    {
        return [
            'status'             => ExtensionStatus::class,
            'from_due_date'      => 'date:Y-m-d',
            'requested_due_date' => 'date:Y-m-d',
            'decided_at'         => 'datetime',
        ];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requested_by')->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'decided_by')->withTrashed();
    }
}
