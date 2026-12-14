<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The last date an employee's tasks were locked through (tasks design §9.3;
 * plan F5). Written by `TaskLocks`, read by `TaskPerformance`: nothing may
 * count on or before it unless it was locked there.
 *
 * @property int $employee_id
 * @property Carbon $locked_through
 */
class TaskLockMark extends Model
{
    protected $fillable = ['employee_id', 'locked_through'];

    protected function casts(): array
    {
        return ['locked_through' => 'date:Y-m-d'];
    }
}
