<?php

declare(strict_types=1);

namespace App\Modules\HR\Exports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Services\SeparationPage;
use App\Modules\HR\Support\PeopleFilterWords;
use App\Modules\HR\Support\WorkPeriods;
use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportFile;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Support\RowScope;
use Closure;

/**
 * المغادرون — the end-of-service page as a file (design §6.4): one row a
 * leaving, whichever tab is open, and the title says which. The reader's own
 * is not there, as on the page.
 *
 * @phpstan-type Row array{employee: Employee, from: ?string, last_day: ?string, reason: ?SeparationReason, company: ?string, status: ?SeparationStatus, back: ?string}
 */
final class SeparationsExport
{
    public function __construct(
        private readonly SeparationPage $page,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @param  array<string, mixed>  $filters  validated */
    public function file(User $reader, string $state, array $filters): ExportFile
    {
        $title = match ($state) {
            'closed'                   => 'المغادرون',
            SeparationPage::UNRECORDED => 'المغادرون بلا سبب مسجل',
            default                    => 'إنهاء الخدمة، '.SeparationPage::STATES[$state]->label(),
        };
        $rows = $this->page->whole($reader, $state, $filters)->toBase()
            ->map(static fn (EmployeeSeparation|Employee $one): array => $one instanceof Employee ? self::unrecorded($one) : self::row($one))->all();
        $units = UnitPath::load();

        $reach = RequestRowScopes::forUser($reader, EmployeeSeparations::PERMISSION);

        return new ExportFile(
            key: 'separations',
            title: $title,
            sheet: 'إنهاء الخدمة',
            fileName: str_replace(['،', ' '], ['', '-'], $title)."-{$this->calendar->today()}.xlsx",
            period: null,
            wholeCompany: $reach->isUnrestricted(),
            filters: $this->words($filters, $reach),
            totals: $this->totals($rows),
            tables: [self::byDivision($rows, $units)],
            columns: $this->columns($units),
            rows: $rows,
            countOnRecord: false,
        );
    }

    /** @return Row */
    private static function row(EmployeeSeparation $record): array
    {
        $periods = WorkPeriods::of($record->employee);

        return [
            'employee' => $record->employee,
            'from'     => $periods->startOf($record),
            'last_day' => $record->last_day->toDateString(),
            'reason'   => $record->reason,
            'company'  => $record->company,
            'status'   => $record->status,
            'back'     => $periods->after($record),
        ];
    }

    /** @return Row */
    private static function unrecorded(Employee $employee): array
    {
        return [
            'employee' => $employee,
            'from'     => $employee->hire_date?->toDateString(),
            'last_day' => $employee->termination_date?->toDateString(),
            'reason'   => null,
            'company'  => null,
            'status'   => null,
            'back'     => null,
        ];
    }

    /** @return list<ExportColumn> */
    private function columns(UnitPath $units): array
    {
        $of = static fn (string $key): Closure => static fn (array $row): ?string => $row[$key];

        return [
            ExportColumn::text('الرقم الوظيفي', static fn (array $row): string => $row['employee']->employee_number),
            ExportColumn::text('الاسم', static fn (array $row): string => $row['employee']->full_name, 28),
            ...UnitColumns::of($units, static fn (array $row): mixed => $row['employee']->department_id),
            ExportColumn::text('المسمى الوظيفي', static fn (array $row): ?string => $row['employee']->jobTitle?->name, 22),
            ExportColumn::date('تاريخ التعيين', $of('from')),
            ExportColumn::date('آخر يوم عمل', $of('last_day')),
            ExportColumn::text('السبب', static fn (array $row): ?string => $row['reason']?->label(), 20),
            ExportColumn::text('الشركة', $of('company'), 20),
            ExportColumn::text('الحالة', static fn (array $row): ?string => $row['status']?->label(), 16),
            ExportColumn::date('تاريخ العودة', $of('back')),
        ];
    }

    /**
     * @param  list<Row>  $rows
     * @return list<array{0: string, 1: int}>
     */
    private function totals(array $rows): array
    {
        $totals = [['العدد', count($rows)]];
        foreach (SeparationReason::cases() as $reason) {
            if (($many = count(array_filter($rows, static fn (array $row): bool => $row['reason'] === $reason))) > 0) {
                $totals[] = [$reason->label(), $many];
            }
        }

        return $totals;
    }

    /**
     * @param  list<Row>  $rows
     * @return array{title: string, head: list<string>, rows: list<list<string|int>>} the largest first
     */
    private static function byDivision(array $rows, UnitPath $units): array
    {
        $many = collect($rows)
            ->groupBy(static fn (array $row): string => $units->divisionOf($row['employee']->department_id === null ? null : (int) $row['employee']->department_id)?->name ?? 'بلا وحدة')
            ->map->count()->sortDesc();

        return [
            'title' => 'حسب الإدارة',
            'head'  => ['الإدارة', 'العدد'],
            'rows'  => $many->map(static fn (int $count, string $name): array => [$name, $count])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{0: string, 1: string}>
     */
    private function words(array $filters, RowScope $reach): array
    {
        $words = PeopleFilterWords::of($filters, $reach);
        if (isset($filters['reason'])) {
            $words[] = ['السبب', SeparationReason::from((int) $filters['reason'])->label()];
        }
        if (($range = PeopleFilterWords::range($filters['from'] ?? null, $filters['to'] ?? null)) !== null) {
            $words[] = ['آخر يوم عمل', $range];
        }

        return $words;
    }
}
