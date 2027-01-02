<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Models\CustodyDeduction;

/**
 * The one place a deduction is approved, refused or cancelled (custody design
 * §7), whoever decided it. Runs in its caller's transaction, which has locked
 * the approval when there is one.
 */
class DeductionOutcome
{
    public function __construct(private readonly CustodyNotifier $notifier) {}

    public function approve(CustodyDeduction $deduction): void
    {
        $deduction->update(['status' => DeductionStatus::Approved, 'approved_at' => now()]);

        if ($deduction->approval !== null) {
            $this->notifier->decided($deduction);
        }
        $this->notifier->deducted($deduction);
    }

    public function reject(CustodyDeduction $deduction): void
    {
        $deduction->update(['status' => DeductionStatus::Rejected]);
        $this->notifier->decided($deduction, (string) $deduction->approval?->steps->last()?->note);
    }

    /** Whoever proposed it withdrew it, unless it already says who cancelled it. */
    public function cancel(CustodyDeduction $deduction, ?User $by = null, ?string $reason = null): void
    {
        $wasApproved = $deduction->status === DeductionStatus::Approved;
        $deduction->update([
            'status'        => DeductionStatus::Cancelled,
            'cancelled_by'  => $by?->getKey() ?? $deduction->cancelled_by ?? $deduction->recorded_by,
            'cancel_reason' => $reason ?? $deduction->cancel_reason,
        ]);

        if ($wasApproved) {
            $this->notifier->deductionCancelled($deduction, $by);
        }
    }
}
