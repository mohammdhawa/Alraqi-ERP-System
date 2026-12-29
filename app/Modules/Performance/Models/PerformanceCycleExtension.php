<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\Departments\Models\Department;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * More time for entry, for one division or for all (evaluation design §9.5).
 *
 * @property ?int $division_id null = every division
 * @property Carbon $due_on
 * @property string $reason
 */
class PerformanceCycleExtension extends Model
{
    use HasAuditLog;

    protected $fillable = ['cycle_id', 'division_id', 'due_on', 'reason', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<Department, $this> */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'division_id')->withTrashed();
    }
}
