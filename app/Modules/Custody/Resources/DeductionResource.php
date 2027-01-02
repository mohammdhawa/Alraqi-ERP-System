<?php

declare(strict_types=1);

namespace App\Modules\Custody\Resources;

use App\Modules\Approvals\Enums\StepStatus;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\HR\Resources\EmployeeStub;

/** One deduction: a line under what happened, and the page المدير العام decides it from (plan K7). */
final class DeductionResource
{
    public const LOADS = ['incident.handover.item', 'incident.handover.employee.department', 'recorder.employee', 'approval.steps'];

    /** @return array<string, mixed> */
    public static function line(CustodyDeduction $deduction): array
    {
        return [
            'id'          => (int) $deduction->getKey(),
            'amount'      => $deduction->amount,
            'state'       => $deduction->status->toArray(),
            'approved_at' => $deduction->approved_at?->toIso8601String(),
            'taken_on'    => $deduction->taken_on?->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    public static function record(CustodyDeduction $deduction, User $reader): array
    {
        $incident = $deduction->incident;
        $handover = $incident->handover;
        $isOwn = CustodyReach::isOwn($reader, (int) $handover->employee_id);
        $records = ! $isOwn && CustodyReach::manages($reader);
        $step = $deduction->approval?->steps->last();

        return [
            ...self::line($deduction),
            'employee' => HandoverResource::person($handover->employee),
            'item'     => ItemResource::stub($handover->item),
            'incident' => [
                'id'          => (int) $incident->getKey(),
                'kind'        => $incident->kind->toArray(),
                'happened_on' => $incident->happened_on->toDateString(),
                'details'     => $incident->details,
                'value'       => $incident->value,
            ],
            'signed'        => $handover->wasSigned() ? ['text' => $handover->signed_text, 'signed_at' => $handover->signed_at->toIso8601String()] : null,
            'recorded_by'   => EmployeeStub::from($deduction->recorder?->employee),
            'recorded_at'   => $deduction->created_at?->toIso8601String(),
            'approval_id'   => $deduction->approval === null ? null : (int) $deduction->approval->getKey(),
            'decided_at'    => $step?->acted_at?->toIso8601String(),
            'refusal_note'  => $step?->status === StepStatus::Rejected ? $step->note : null,
            'cancel_reason' => $isOwn ? null : $deduction->cancel_reason,
            'can'           => [
                'decide' => $step?->isPending() === true && $reader->employee_id !== null && (int) $step->approver_id === (int) $reader->employee_id,
                'cancel' => $records && in_array($deduction->status, [DeductionStatus::Waiting, DeductionStatus::Approved], true),
                'take'   => $records && $deduction->status === DeductionStatus::Approved,
            ],
        ];
    }
}
