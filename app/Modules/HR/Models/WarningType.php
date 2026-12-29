<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\HR\Enums\WarningCriterion;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * نوع الإنذار — one entry of HR's list (evaluation design §11.7). A type that
 * was used is retired (`is_active`), never deleted.
 *
 * @property string $name
 * @property WarningCriterion $criterion
 * @property bool $is_active
 */
class WarningType extends Model
{
    use HasAuditLog;
    use SoftDeletes;

    protected $fillable = ['name', 'criterion', 'is_active'];

    protected $attributes = ['is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'criterion' => WarningCriterion::class,
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<EmployeeWarning, $this> */
    public function warnings(): HasMany
    {
        return $this->hasMany(EmployeeWarning::class);
    }
}
