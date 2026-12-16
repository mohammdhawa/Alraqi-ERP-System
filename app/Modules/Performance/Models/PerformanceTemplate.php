<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models;

use App\Modules\HR\Models\JobTitle;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who a set of weights is for (evaluation design §6.1). The default serves
 * every job title no other template names.
 *
 * @property string $name
 * @property bool $is_default
 */
class PerformanceTemplate extends Model
{
    use HasAuditLog;

    protected $fillable = ['name', 'is_default'];

    protected $attributes = ['is_default' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    /** @return BelongsToMany<JobTitle, $this> */
    public function jobTitles(): BelongsToMany
    {
        return $this->belongsToMany(JobTitle::class, 'performance_template_job_titles', 'template_id', 'job_title_id')->orderBy('job_titles.name');
    }

    /** @return HasMany<PerformanceTemplateVersion, $this> newest quarter first */
    public function versions(): HasMany
    {
        return $this->hasMany(PerformanceTemplateVersion::class, 'template_id')->orderByDesc('effective_from');
    }
}
