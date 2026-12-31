<?php

declare(strict_types=1);

namespace App\Modules\Requests\Models;

use App\Modules\Approvals\Contracts\Approvable;
use App\Modules\Approvals\Contracts\LimitsReassignment;
use App\Modules\Approvals\Contracts\RefusedWithReason;
use App\Modules\Approvals\Contracts\RestrictsApprovalVisibility;
use App\Modules\Approvals\Enums\ApproverNotice;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Approvals\Support\ApprovalSummary;
use App\Modules\Approvals\Support\ApproverMessage;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Policies\AdministrativeRequestPolicy;
use App\Modules\Requests\Services\RequestOutcome;
use App\Modules\Requests\Support\DataChange;
use App\Modules\Requests\Support\RequestReach;
use App\Modules\Requests\Support\RequestRoute;
use App\Shared\Models\Attachment;
use App\Shared\Services\AccessScope;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What one employee asked for (administrative requests design §11).
 * `RequestSending` sends it; `RequestOutcome` alone writes its state.
 *
 * @property int $id
 * @property int $employee_id
 * @property int $type_id
 * @property string $type_name as it was called when this was sent
 * @property array<string, mixed>|null $details
 * @property string|null $text
 * @property RequestStatus $status
 * @property Carbon|null $decided_at
 */
#[UsePolicy(AdministrativeRequestPolicy::class)]
class AdministrativeRequest extends Model implements Approvable, LimitsReassignment, RefusedWithReason, RestrictsApprovalVisibility
{
    use HasAuditLog;

    protected $fillable = ['employee_id', 'type_id', 'type_name', 'details', 'text', 'status', 'decided_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'details'    => 'array',
            'status'     => RequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<AdministrativeRequestType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(AdministrativeRequestType::class, 'type_id')->withTrashed();
    }

    /** @return MorphOne<Approval, $this> */
    public function approval(): MorphOne
    {
        return $this->morphOne(Approval::class, 'approvable');
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    // ── Approvable (design §4) ───────────────────────────────────────────

    public function approvalRequester(): Employee
    {
        return $this->employee;
    }

    /** The record may have moved since it was sent (plan R5): read under the employee's lock, which the write holds too. */
    public function canBeApproved(): ?string
    {
        return $this->changes() === [] ? null : DataChange::refusal($this->lockedEmployee(), $this->changes());
    }

    /** @return array<string, array{from: int|string|null, to: int|string|null}> of a data change */
    public function changes(): array
    {
        return $this->details['changes'] ?? [];
    }

    public function lockedEmployee(): Employee
    {
        return Employee::withTrashed()->lockForUpdate()->findOrFail($this->employee_id);
    }

    public function onApprovalDecided(Approval $approval): void
    {
        app(RequestOutcome::class)->decided($this, $approval);
    }

    /** HR's step of a built-in type prints or writes, so it is not anybody's (plan R4). */
    public function refusalToReassign(ApprovalStep $step, Employee $to): ?string
    {
        return app(RequestRoute::class)->refusalToReassign($this->type, $step, $to);
    }

    /** Whoever reads them all, company-wide: that list cannot tell one unit's from another's (plan R3). */
    public static function mayReadApprovalsWithoutBeingParty(User $user): bool
    {
        return app(AccessScope::class)->reachesEverything($user, RequestReach::VIEW);
    }

    public function describeForApprover(ApproverNotice $notice): ApproverMessage
    {
        $name = $this->employee->full_name;

        return match ($notice) {
            ApproverNotice::Submitted       => new ApproverMessage("{$this->type_name} جديد", "{$name} أرسل طلباً."),
            ApproverNotice::YourTurn        => new ApproverMessage("دورك لمراجعة {$this->type_name}", "يرجى مراجعة طلب {$name}."),
            ApproverNotice::ReassignedNow   => new ApproverMessage("تم إسنادك لاعتماد {$this->type_name}", "طلب {$name} بانتظار مراجعتك الآن."),
            ApproverNotice::ReassignedAhead => new ApproverMessage("تم إسنادك لاعتماد {$this->type_name}", "أصبحت ضمن مسار اعتماد طلب {$name}."),
        };
    }

    public function approvalSummary(): ApprovalSummary
    {
        return new ApprovalSummary("{$this->type_name}: {$this->employee->full_name}", $this->summary());
    }

    /** What it asks for, in one line. */
    public function summary(): ?string
    {
        if ($this->changes() !== []) {
            return DataChange::summary($this->changes());
        }

        return $this->text === null ? null : Str::limit((string) Str::of($this->text)->squish(), 80, '…');
    }

    /** @return array<int, string> */
    public static function approvalSummaryRelations(): array
    {
        return ['employee'];
    }

    public static function approverRowDetails(Collection $subjects, bool $decided): array
    {
        return [];
    }

    /** @param  Builder<self>  $query */
    public function scopeInState(Builder $query, RequestStatus $status): void
    {
        $query->where('status', $status);
    }
}
