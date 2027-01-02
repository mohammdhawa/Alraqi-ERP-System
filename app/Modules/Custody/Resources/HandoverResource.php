<?php

declare(strict_types=1);

namespace App\Modules\Custody\Resources;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;

/** One item in one person's hands, for whoever records or reads custody. */
final class HandoverResource
{
    /** What `full()` reads, beside the item. */
    public const LOADS = ['employee.department', 'recorder.employee', 'incidents.deductions', 'incidents.liveDeduction'];

    /** @return array<string, mixed> */
    public static function record(CustodyHandover $handover): array
    {
        return [
            'id'               => (int) $handover->getKey(),
            'item'             => ItemResource::stub($handover->item),
            'employee'         => self::person($handover->employee),
            'status'           => $handover->status->toArray(),
            'handed_on'        => $handover->handed_on?->toDateString(),   // null is «قبل النظام»
            'condition'        => $handover->condition->toArray(),
            'defects'          => $handover->defects,
            'extras'           => $handover->extras,
            'signed_at'        => $handover->signed_at?->toIso8601String(),
            'objection'        => $handover->objection,
            'returned_on'      => $handover->returned_on?->toDateString(),
            'return_condition' => $handover->return_condition?->toArray(),
            'return_defects'   => $handover->return_defects,
            'return_note'      => $handover->return_note,
            'cancel_reason'    => $handover->cancel_reason,
            'recorded_at'      => $handover->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> with what was signed and what happened to it, as this reader may know it */
    public static function full(CustodyHandover $handover, User $reader): array
    {
        $record = [
            ...self::record($handover),
            'signed_text' => $handover->signed_text,
            'recorded_by' => EmployeeStub::from($handover->recorder?->employee),
            'incidents'   => $handover->incidents->map(static fn (CustodyIncident $one): array => IncidentResource::record($one, $reader))->all(),
        ];
        if (CustodyReach::isOwn($reader, (int) $handover->employee_id)) {
            unset($record['return_note']);   // Finance's own
        }

        return $record;
    }

    /** @return array<string, mixed> name, number and unit, nothing else (design §9) */
    public static function person(Employee $employee): array
    {
        return [...EmployeeStub::from($employee), 'department' => $employee->department?->only(['id', 'name'])];
    }
}
