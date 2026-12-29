<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\HR\Models\Employee;
use App\Shared\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * A manager's dated note about an employee (evaluation design §11.1). Never
 * edited, deleted or shown to the employee.
 *
 * NO HasAuditLog, deliberately: the audit log's readers may not see its text
 * (evaluation design §10).
 *
 * @property Carbon $noted_on
 */
class PerformanceNote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['employee_id', 'author_id', 'body', 'noted_on'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['noted_on' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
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
