<?php

declare(strict_types=1);

namespace App\Modules\HR\Resources;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Support\SeparationPrivacy;
use App\Modules\HR\Support\WorkPeriod;
use App\Modules\HR\Support\WorkPeriods;
use Illuminate\Support\Carbon;

/**
 * «فترات العمل» (end-of-service design §10). The record and its reason are
 * left out for whoever does not manage the end of service, and of one's own.
 */
final class PeriodResource
{
    /** @return array{first_hired_on: ?string, periods: list<array<string, mixed>>} */
    public static function for(Employee $employee, User $reader): array
    {
        $manages = EmployeeSeparations::manages($reader, $employee);
        $periods = WorkPeriods::of(SeparationPrivacy::seenBy($reader, $employee))->all();
        $isHere = $employee->status->isEmployed();
        $last = array_key_last($periods);

        return [
            'first_hired_on' => $periods[0]->from,
            'periods'        => array_map(static fn (WorkPeriod $period, int $at): array => [
                'from'    => $period->from,
                'to'      => $period->to,
                'days'    => $period->from === null || $period->to === null ? null : (int) Carbon::parse($period->from)->diffInDays(Carbon::parse($period->to)) + 1,
                'current' => $isHere && $at === $last,
                ...($manages ? [
                    'separation_id' => $period->record === null ? null : (int) $period->record->getKey(),
                    'reason'        => $period->record?->reason->toArray(),
                ] : []),
            ], $periods, array_keys($periods)),
        ];
    }
}
