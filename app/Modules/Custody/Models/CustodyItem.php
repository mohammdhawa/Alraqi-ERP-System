<?php

declare(strict_types=1);

namespace App\Modules\Custody\Models;

use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Enums\ItemType;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One item that is handed to people (custody design §4). `state` is written by
 * the services alone, under a lock on this row.
 *
 * @property int $id
 * @property ItemType $type
 * @property string $name
 * @property string|null $number
 * @property string|null $value
 * @property string|null $note
 * @property ItemState $state
 * @property string|null $retire_reason
 */
class CustodyItem extends Model
{
    use HasAuditLog;

    protected $fillable = ['type', 'name', 'number', 'value', 'note', 'state', 'retire_reason', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type'  => ItemType::class,
            'value' => 'decimal:2',
            'state' => ItemState::class,
        ];
    }

    /** @return HasMany<CustodyHandover, $this> */
    public function handovers(): HasMany
    {
        return $this->hasMany(CustodyHandover::class, 'item_id');
    }

    /** @return HasOne<CustodyHandover, $this> the one that is open: who has it now */
    public function current(): HasOne
    {
        return $this->hasOne(CustodyHandover::class, 'item_id')->whereIn('status', HandoverStatus::open());
    }

    /** @return HasOne<CustodyHandover, $this> the last that ended in a loss */
    public function lastLoss(): HasOne
    {
        return $this->hasOne(CustodyHandover::class, 'item_id')
            ->ofMany(['id' => 'max'], static fn (Builder $query) => $query->where('status', HandoverStatus::Lost));
    }

    /** Whoever has it, or lost it. */
    public function holding(): ?CustodyHandover
    {
        return match ($this->state) {
            ItemState::WithEmployee => $this->current,
            ItemState::Lost         => $this->lastLoss,
            default                 => null,
        };
    }

    /** @param  Builder<self>  $query */
    public function scopeInState(Builder $query, ItemState $state): void
    {
        $query->where('state', $state);
    }
}
