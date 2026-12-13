<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An employee from any unit following a task (tasks design §5.4, T6). Never
 * counted; never the task's assignee or assigner.
 *
 * @property int $task_id
 * @property int $employee_id
 */
class TaskCollaborator extends Model
{
    protected $fillable = ['task_id', 'employee_id', 'added_by'];

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }
}
