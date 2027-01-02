<?php

declare(strict_types=1);

namespace App\Modules\HR\Exports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Resources\ContractResource;
use App\Modules\HR\Services\ContractStatusList;
use App\Modules\HR\Services\EmployeeContracts;
use App\Modules\HR\Support\ContractHistory;
use App\Modules\HR\Support\PeopleFilterWords;
use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportFile;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Support\RowScope;
use Closure;

/**
 * العقود — the contracts page as a file (design §6.4), the tab included. What
 * a contract says comes from ContractResource, which leaves HR's note and the
 * manager's opinion out of the reader's own.
 */
final class ContractsExport
{
    public function __construct(
        private readonly ContractStatusList $list,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @param  array<string, mixed>  $filters  validated */
    public function file(User $reader, array $filters): ExportFile
    {
        $today = $this->calendar->today();
        $state = isset($filters['state']) ? ContractState::from($filters['state'])->label() : null;
        $rows = array_map(
            static function (array $row) use ($reader, $today): array {
                $last = $row['history']->last();

                return [
                    'employee'  => $row['employee'],
                    'state'     => $row['state'],
                    'contract'  => $last === null ? null : ContractResource::for($last, $row['history'], $row['employee'], $reader),
                    'days_left' => $last === null ? null : ContractHistory::daysLeft($last, $today),
                ];
            },
            ContractStatusList::inState($this->list->rows($reader, $today, $filters), $filters['state'] ?? null),
        );

        $reach = RequestRowScopes::forUser($reader, EmployeeContracts::PERMISSION);

        return new ExportFile(
            key: 'contracts',
            title: $state === null ? 'العقود' : "العقود، {$state}",
            sheet: 'العقود',
            fileName: ($state === null ? 'العقود' : 'العقود-'.str_replace(' ', '-', $state))."-{$today}.xlsx",
            period: null,
            wholeCompany: $reach->isUnrestricted(),
            filters: $this->words($filters, $reach),
            totals: $this->totals($rows),
            tables: [],
            columns: $this->columns(UnitPath::load()),
            rows: $rows,
        );
    }

    /** @return list<ExportColumn> */
    private function columns(UnitPath $units): array
    {
        $contract = static fn (string $path): Closure => static fn (array $row): mixed => data_get($row['contract'], $path);

        return [
            ExportColumn::text('الرقم الوظيفي', static fn (array $row): string => $row['employee']->employee_number),
            ExportColumn::text('الاسم', static fn (array $row): string => $row['employee']->full_name, 28),
            ...UnitColumns::of($units, static fn (array $row): mixed => $row['employee']->department_id),
            ExportColumn::text('المسمى الوظيفي', static fn (array $row): ?string => $row['employee']->jobTitle?->name, 22),
            ExportColumn::text('نوع التوظيف', static fn (array $row): ?string => $row['employee']->employment_type?->label(), 13),
            ExportColumn::text('حالة العقد', static fn (array $row): string => $row['state']->label(), 14),
            ExportColumn::text('نوع العقد', $contract('kind.label'), 16),
            ExportColumn::date('من', $contract('starts_on')),
            ExportColumn::date('إلى', $contract('ends_on')),
            ExportColumn::date('ينتهي فعلياً', $contract('counts_until')),
            ExportColumn::number('الأيام الباقية', static fn (array $row): ?int => $row['days_left'], 10),
            ExportColumn::yesNo('نسخة موقعة', $contract('has_copy'), 10),
            ExportColumn::text('رأي المدير', $contract('opinion.advice.label'), 16),
            ExportColumn::text('ملاحظة المدير', $contract('opinion.note'), 30),
            ExportColumn::text('ملاحظة الموارد البشرية', $contract('note'), 30),
        ];
    }

    /**
     * @param  list<array{state: ContractState}>  $rows
     * @return list<array{0: string, 1: int}>
     */
    private function totals(array $rows): array
    {
        $totals = [['العدد', count($rows)]];
        foreach (ContractState::cases() as $state) {
            if (($many = count(array_filter($rows, static fn (array $row): bool => $row['state'] === $state))) > 0) {
                $totals[] = [$state->label(), $many];
            }
        }

        return $totals;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{0: string, 1: string}>
     */
    private function words(array $filters, RowScope $reach): array
    {
        $words = PeopleFilterWords::of($filters, $reach);
        if (isset($filters['kind'])) {
            $words[] = ['نوع العقد', ContractKind::from((int) $filters['kind'])->label()];
        }
        if (filter_var($filters['without_copy'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $words[] = ['النسخة الموقعة', 'بلا نسخة موقعة'];
        }

        return $words;
    }
}
