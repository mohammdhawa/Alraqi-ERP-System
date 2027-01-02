<?php

declare(strict_types=1);

namespace App\Modules\Custody\Resources;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Support\CustodyPrivacy;
use App\Modules\Custody\Support\CustodyReach;

/** What was lost or damaged, for whoever records or reads custody. */
final class IncidentResource
{
    /** @return array<string, mixed> a line under «حسومات», where nobody finds their own */
    public static function row(CustodyIncident $incident): array
    {
        $deduction = $incident->liveDeduction;

        return [
            'incident_id' => (int) $incident->getKey(),
            'kind'        => $incident->kind->toArray(),
            'happened_on' => $incident->happened_on->toDateString(),
            'value'       => $incident->value,
            'settlement'  => $incident->settlement(),
            'employee'    => HandoverResource::person($incident->handover->employee),
            'item'        => ItemResource::stub($incident->handover->item),
            'deduction'   => $deduction === null ? null : ['id' => (int) $deduction->getKey(), 'amount' => $deduction->amount, 'state' => $deduction->status->toArray()],
        ];
    }

    /** @return array<string, mixed> */
    public static function record(CustodyIncident $incident, User $reader): array
    {
        $isOwn = CustodyReach::isOwn($reader, (int) $incident->handover->employee_id);

        return [
            'id'          => (int) $incident->getKey(),
            'handover_id' => (int) $incident->handover_id,
            'kind'        => $incident->kind->toArray(),
            'happened_on' => $incident->happened_on->toDateString(),
            'details'     => $incident->details,
            'value'       => $incident->value,
            'settlement'  => CustodyPrivacy::settlement($incident, $reader),
            ...($isOwn ? [] : ['no_deduction_reason' => $incident->no_deduction_reason]),
            'deductions' => $incident->deductions
                ->reject(static fn (CustodyDeduction $one): bool => $isOwn && CustodyPrivacy::isUntold($one))
                ->map(DeductionResource::line(...))->values()->all(),
            'recorded_at' => $incident->created_at?->toIso8601String(),
        ];
    }
}
