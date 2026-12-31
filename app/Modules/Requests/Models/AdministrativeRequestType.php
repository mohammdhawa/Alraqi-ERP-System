<?php

declare(strict_types=1);

namespace App\Modules\Requests\Models;

use App\Modules\Requests\Enums\AttachmentRule;
use App\Modules\Requests\Enums\RequestKind;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One kind of administrative request: a built-in one, which has a `key`, or
 * one HR added (administrative requests design §4, §8).
 *
 * @property int $id
 * @property RequestKind|null $key
 * @property string $name
 * @property string|null $description
 * @property list<string|array{unit: int}> $route who decides, in order: "manager", "hr", {"unit": id}
 * @property AttachmentRule $attachment
 * @property bool $is_active
 */
class AdministrativeRequestType extends Model
{
    use HasAuditLog;
    use SoftDeletes;

    protected $fillable = ['key', 'name', 'description', 'route', 'attachment', 'is_active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'key'        => RequestKind::class,
            'route'      => 'array',
            'attachment' => AttachmentRule::class,
            'is_active'  => 'boolean',
        ];
    }

    public function isBuiltIn(): bool
    {
        return $this->key !== null;
    }

    /** @return HasMany<AdministrativeRequest, $this> */
    public function requests(): HasMany
    {
        return $this->hasMany(AdministrativeRequest::class, 'type_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
