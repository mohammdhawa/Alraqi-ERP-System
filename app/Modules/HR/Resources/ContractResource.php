<?php

declare(strict_types=1);

namespace App\Modules\HR\Resources;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Services\EmployeeContracts;
use App\Modules\HR\Support\ContractHistory;
use App\Modules\HR\Support\PaperReach;

/**
 * One contract, as this reader may see it (contracts design §8). A key left
 * out is what they may not see: which paper the signed copy is, without the
 * salary reach; HR's note and the manager's opinion, without the permission,
 * and always on their own contract.
 *
 * It queries nothing for a contract loaded with `LOADS`.
 */
final class ContractResource
{
    public const LOADS = ['copy', 'adviser'];

    /** @return array<string, mixed> */
    public static function for(EmployeeContract $contract, ContractHistory $history, Employee $employee, User $reader): array
    {
        $data = [
            ...self::dates($contract, $history),
            'in_force'    => $history->inForceOn(app(AttendanceCalendar::class)->today()) === $contract,
            'recorded_at' => $contract->created_at?->toIso8601String(),
            'has_copy'    => $contract->copy !== null,
        ];

        if (PaperReach::mayRead($reader, EmployeeDocumentType::Contract, $employee)) {
            $data['copy'] = self::copy($contract->copy);
        }

        if (EmployeeContracts::manages($reader, $employee)) {
            $data['note'] = $contract->hr_note;
            $data['opinion'] = self::opinion($contract);
        }

        return $data;
    }

    /** @return array{id: int, kind: array{value: int, label: string}, starts_on: string, ends_on: ?string, counts_until: ?string} */
    public static function dates(EmployeeContract $contract, ContractHistory $history): array
    {
        return [
            'id'           => (int) $contract->getKey(),
            'kind'         => $contract->kind->toArray(),
            'starts_on'    => $contract->starts_on->toDateString(),
            'ends_on'      => $contract->ends_on?->toDateString(),
            'counts_until' => $history->endOf($contract),
        ];
    }

    /** @return array{id: int, original_name: ?string, mime_type: ?string}|null */
    public static function copy(?EmployeeDocument $paper): ?array
    {
        return $paper?->only(['id', 'original_name', 'mime_type']);
    }

    /** @return array<string, mixed>|null */
    public static function opinion(EmployeeContract $contract): ?array
    {
        return $contract->advice === null ? null : [
            'advice' => $contract->advice->toArray(),
            'note'   => $contract->advice_note,
            'by'     => EmployeeStub::from($contract->adviser),
            'at'     => $contract->advised_at?->toIso8601String(),
        ];
    }
}
