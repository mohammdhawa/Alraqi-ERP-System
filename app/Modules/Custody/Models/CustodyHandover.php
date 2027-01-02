<?php

declare(strict_types=1);

namespace App\Modules\Custody\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemCondition;
use App\Modules\Documents\Enums\Confirmation;
use App\Modules\HR\Models\Employee;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One item in one person's hands, from the day it was given to them to its
 * return or loss (custody design §5, §6). Nothing in it changes once signed
 * but how it ends.
 *
 * @property int $id
 * @property int $item_id
 * @property int $employee_id
 * @property Carbon|null $handed_on null for «قبل النظام»
 * @property ItemCondition $condition
 * @property string|null $defects
 * @property string|null $extras
 * @property HandoverStatus $status
 * @property Carbon|null $asked_at
 * @property Carbon|null $signed_at
 * @property array<string, string|null>|null $signed_text
 * @property string|null $objection
 * @property Carbon|null $returned_on
 * @property ItemCondition|null $return_condition
 * @property string|null $return_defects
 * @property string|null $return_note
 */
class CustodyHandover extends Model
{
    use HasAuditLog;

    protected $fillable = [
        'item_id', 'employee_id', 'handed_on', 'condition', 'defects', 'extras', 'status', 'asked_at',
        'signed_at', 'signature_id', 'confirmed_by', 'signed_text', 'objection', 'objected_at',
        'returned_on', 'return_condition', 'return_defects', 'return_note', 'cancel_reason',
        'recorded_by', 'returned_by', 'cancelled_by', 'reminded_3_at', 'reminded_7_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'handed_on'        => 'date',
            'condition'        => ItemCondition::class,
            'status'           => HandoverStatus::class,
            'asked_at'         => 'datetime',
            'signed_at'        => 'datetime',
            'confirmed_by'     => Confirmation::class,
            'signed_text'      => 'array',
            'objected_at'      => 'datetime',
            'returned_on'      => 'date',
            'return_condition' => ItemCondition::class,
            'reminded_3_at'    => 'datetime',
            'reminded_7_at'    => 'datetime',
        ];
    }

    /** @return BelongsTo<CustodyItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CustodyItem::class, 'item_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return HasMany<CustodyIncident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(CustodyIncident::class, 'handover_id')->chaperone('handover')->orderBy('id');
    }

    /** @param  Builder<self>  $query  in their hands, signed for or not */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), HandoverStatus::open());
    }

    /**
     * Asks for the signature anew, over what is now written: an objection is
     * answered, and the reminders count from today.
     *
     * @param  array<string, mixed>  $changes
     */
    public function askAgain(array $changes = []): void
    {
        $this->update([
            ...$changes,
            'status'        => HandoverStatus::Awaiting,
            'asked_at'      => now(),
            'objection'     => null,
            'objected_at'   => null,
            'reminded_3_at' => null,
            'reminded_7_at' => null,
        ]);
    }

    /** Whether they ever signed for it, whatever became of it since. */
    public function wasSigned(): bool
    {
        return $this->signed_at !== null;
    }
}
