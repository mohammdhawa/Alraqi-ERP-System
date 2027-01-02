<?php

declare(strict_types=1);

namespace App\Modules\Custody\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A loss or damage of an item while it was someone's (custody design §7).
 *
 * ⚠️ `no_deduction_reason` is never shown to that person: `CustodyPrivacy`.
 *
 * @property int $id
 * @property int $handover_id
 * @property IncidentKind $kind
 * @property Carbon $happened_on
 * @property string $details
 * @property string $value
 * @property string|null $no_deduction_reason
 */
class CustodyIncident extends Model
{
    use HasAuditLog;

    protected $fillable = ['handover_id', 'kind', 'happened_on', 'details', 'value', 'no_deduction_reason', 'recorded_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind'        => IncidentKind::class,
            'happened_on' => 'date',
            'value'       => 'decimal:2',
        ];
    }

    /** @return BelongsTo<CustodyHandover, $this> */
    public function handover(): BelongsTo
    {
        return $this->belongsTo(CustodyHandover::class, 'handover_id');
    }

    /** @return HasMany<CustodyDeduction, $this> */
    public function deductions(): HasMany
    {
        return $this->hasMany(CustodyDeduction::class, 'incident_id')->orderBy('id');
    }

    /** @return HasOne<CustodyDeduction, $this> the one waiting, approved or taken */
    public function liveDeduction(): HasOne
    {
        return $this->hasOne(CustodyDeduction::class, 'incident_id')->whereIn('status', DeductionStatus::live());
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** What was settled about money: `undecided` until something is (plan K6). */
    public function settlement(): string
    {
        return match ($this->liveDeduction?->status) {
            DeductionStatus::Waiting  => 'waiting',
            DeductionStatus::Approved => 'approved',
            DeductionStatus::Taken    => 'taken',
            default                   => $this->no_deduction_reason === null ? 'undecided' : 'waived',
        };
    }
}
