<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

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
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Services\SeparationOutcome;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Collection;

/**
 * The ending of one employee's service, from its recording to its closing
 * (end-of-service design §4, §12). `EmployeeSeparations` records and corrects,
 * `SeparationOutcome` approves, refuses and cancels, `SeparationClosing` closes.
 *
 * ⚠️ Never shown to the person it is about, by any route: `SeparationPrivacy`.
 */
class EmployeeSeparation extends Model implements Approvable, DecidedInPerson, RestrictsApprovalVisibility
{
    use HasAuditLog;

    protected $fillable = [
        'employee_id', 'reason', 'company', 'explanation', 'starts_on', 'last_day', 'note', 'status',
        'department_id', 'next_manager_id', 'leave_vacant',
        'recorded_by', 'cancelled_by', 'cancel_reason', 'approved_at', 'closed_at', 'handover',
        'notified_7_at', 'notified_1_at', 'overdue_notified_at', 'failed_notified_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reason'              => SeparationReason::class,
            'status'              => SeparationStatus::class,
            'starts_on'           => 'date',
            'last_day'            => 'date',
            'leave_vacant'        => 'boolean',
            'approved_at'         => 'datetime',
            'closed_at'           => 'datetime',
            'handover'            => 'array',
            'notified_7_at'       => 'datetime',
            'notified_1_at'       => 'datetime',
            'overdue_notified_at' => 'datetime',
            'failed_notified_at'  => 'datetime',
        ];
    }

    /** @param  Builder<self>  $query  waiting for a decision, or for the last day */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', SeparationStatus::open());
    }

    /** @param  Builder<self>  $query */
    public function scopeInState(Builder $query, SeparationStatus $status): void
    {
        $query->where('status', $status);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<Department, $this> the unit they managed when it was recorded */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id')->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function nextManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'next_manager_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return MorphOne<Approval, $this> none for one approved as it was recorded */
    public function approval(): MorphOne
    {
        return $this->morphOne(Approval::class, 'approvable');
    }

    // ── Approvable (design §4.3) ─────────────────────────────────────────

    /** Whoever recorded it: `EmployeeSeparations::record()` lets nobody else in than an employee. */
    public function approvalRequester(): Employee
    {
        return $this->recorder->employee;
    }

    public function canBeApproved(): ?string
    {
        // Approved by who was المدير العام, it would end a service without him.
        $approver = $this->approval?->steps->first(static fn (ApprovalStep $step): bool => $step->isPending())?->approver_id;
        if ((int) $approver !== (int) app(UnitManagers::class)->generalManager()?->getKey()) {
            return 'تغيّر المدير العام. يُسحب هذا الطلب ويُسجَّل من جديد.';
        }
        $hired = $this->employee->hire_date;

        return $hired !== null && $this->last_day->lt($hired) ? 'آخر يوم عمل قبل تاريخ التعيين.' : null;
    }

    public function onApprovalDecided(Approval $approval): void
    {
        $outcome = app(SeparationOutcome::class);

        match ($approval->status) {
            ApprovalStatus::Approved  => $outcome->approve($this),
            ApprovalStatus::Rejected  => $outcome->reject($this),
            ApprovalStatus::Cancelled => $outcome->cancel($this),
            ApprovalStatus::Pending   => null,
        };
    }

    public function describeForApprover(ApproverNotice $notice): ApproverMessage
    {
        return new ApproverMessage('طلب إنهاء خدمة', "{$this->employee->full_name}، آخر يوم عمل: {$this->last_day->toDateString()}.");
    }

    public function approvalSummary(): ApprovalSummary
    {
        $reason = $this->reason->label().($this->company === null ? '' : " ({$this->company})");

        return new ApprovalSummary("إنهاء خدمة: {$this->employee->full_name}", "{$reason} · آخر يوم {$this->last_day->toDateString()}");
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

    public static function reassignmentRefusal(): string
    {
        return 'قرار إنهاء الخدمة للمدير العام وحده.';
    }

    /**
     * Nobody: whoever manages these reads the decision on the record itself,
     * where the person it is about finds nothing (design §4.3, §9).
     */
    public static function mayReadApprovalsWithoutBeingParty(User $user): bool
    {
        return false;
    }
}
