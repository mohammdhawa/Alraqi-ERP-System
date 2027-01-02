<?php

declare(strict_types=1);

namespace App\Modules\Custody\Models;

use App\Modules\Approvals\Contracts\Approvable;
use App\Modules\Approvals\Contracts\DecidedInPerson;
use App\Modules\Approvals\Contracts\RestrictsApprovalVisibility;
use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Enums\ApproverNotice;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Approvals\Support\ApprovalSummary;
use App\Modules\Approvals\Support\ApproverMessage;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Services\DeductionOutcome;
use App\Modules\Custody\Support\CustodyPrivacy;
use App\Modules\Custody\Support\Dollars;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * An amount proposed to be taken for a loss or damage (custody design §7).
 * `CustodyDeductions` proposes it, `DeductionOutcome` decides it.
 *
 * ⚠️ Until it is approved, never shown to the person it is about, by any
 * route: `CustodyPrivacy`.
 *
 * @property int $id
 * @property int $incident_id
 * @property string $amount
 * @property DeductionStatus $status
 * @property Carbon|null $approved_at
 * @property Carbon|null $taken_on
 * @property string|null $cancel_reason
 */
class CustodyDeduction extends Model implements Approvable, DecidedInPerson, RestrictsApprovalVisibility
{
    use HasAuditLog;

    protected $fillable = ['incident_id', 'amount', 'status', 'approved_at', 'taken_on', 'cancel_reason', 'recorded_by', 'cancelled_by', 'taken_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount'      => 'decimal:2',
            'status'      => DeductionStatus::class,
            'approved_at' => 'datetime',
            'taken_on'    => 'date',
        ];
    }

    /**
     * In a URL, one the reader was not told of is not found, whatever they may
     * do with others': here, before anything else can answer otherwise.
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $deduction = parent::resolveRouteBinding($value, $field);
        $reader = request()->user();

        return $deduction instanceof self && $reader instanceof User && CustodyPrivacy::hides($reader, $deduction) ? null : $deduction;
    }

    /** @return BelongsTo<CustodyIncident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(CustodyIncident::class, 'incident_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return MorphOne<Approval, $this> none for one approved as it was recorded */
    public function approval(): MorphOne
    {
        return $this->morphOne(Approval::class, 'approvable');
    }

    // ── Approvable (design §7) ───────────────────────────────────────────

    /** Whoever proposed it: `CustodyDeductions::propose()` lets nobody else in than an employee. */
    public function approvalRequester(): Employee
    {
        return $this->recorder->employee;
    }

    public function canBeApproved(): ?string
    {
        // Approved by who was المدير العام, it would take money without him.
        $approver = $this->approval?->steps->first(static fn (ApprovalStep $step): bool => $step->isPending())?->approver_id;

        return (int) $approver === (int) app(UnitManagers::class)->generalManager()?->getKey()
            ? null
            : 'تغيّر المدير العام. يُلغى هذا الاقتراح ويُسجَّل من جديد.';
    }

    public function onApprovalDecided(Approval $approval): void
    {
        $outcome = app(DeductionOutcome::class);

        match ($approval->status) {
            ApprovalStatus::Approved  => $outcome->approve($this),
            ApprovalStatus::Rejected  => $outcome->reject($this),
            ApprovalStatus::Cancelled => $outcome->cancel($this),
            ApprovalStatus::Pending   => null,
        };
    }

    public function describeForApprover(ApproverNotice $notice): ApproverMessage
    {
        $handover = $this->incident->handover;

        return new ApproverMessage('حسم عهدة بانتظار قرارك', "{$handover->employee->full_name}، {$handover->item->name}: ".Dollars::text($this->amount).'.');
    }

    /** What happened is in it: the app shows المدير العام nothing else (plan K7). */
    public function approvalSummary(): ApprovalSummary
    {
        $incident = $this->incident;

        return new ApprovalSummary("حسم عهدة: {$incident->handover->employee->full_name}", implode(' · ', [
            $incident->handover->item->name,
            "{$incident->kind->label()} {$incident->happened_on->toDateString()}",
            'القيمة '.Dollars::text($incident->value),
            'الحسم '.Dollars::text($this->amount),
            Str::limit($incident->details, 80, '…'),
        ]));
    }

    /** @return array<int, string> */
    public static function approvalSummaryRelations(): array
    {
        return ['incident.handover.employee', 'incident.handover.item'];
    }

    public static function approverRowDetails(Collection $subjects, bool $decided): array
    {
        return [];
    }

    public static function reassignmentRefusal(): string
    {
        return 'قرار الحسم للمدير العام وحده.';
    }

    /** Nobody: whoever reads custody reads the decision there, where the person it is about finds nothing (design §9). */
    public static function mayReadApprovalsWithoutBeingParty(User $user): bool
    {
        return false;
    }
}
