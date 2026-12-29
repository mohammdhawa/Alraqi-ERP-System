<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One paper HR requires (employee file design §6): of everyone, or of the
 * holders of its job titles.
 */
class EmployeePaperRequirement extends Model
{
    use HasAuditLog;

    protected $fillable = ['type', 'for_everyone'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type'         => EmployeeDocumentType::class,
            'for_everyone' => 'boolean',
        ];
    }

    /** @return BelongsToMany<JobTitle, $this> */
    public function jobTitles(): BelongsToMany
    {
        return $this->belongsToMany(JobTitle::class, 'employee_paper_requirement_job_title', 'requirement_id', 'job_title_id');
    }
}
