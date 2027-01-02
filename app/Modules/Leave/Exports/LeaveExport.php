<?php

declare(strict_types=1);

namespace App\Modules\Leave\Exports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Exports\UnitColumns;
use App\Modules\HR\Support\PeopleFilterWords;
use App\Modules\Leave\Enums\LeaveOrigin;
use App\Modules\Leave\Enums\LeaveStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Services\LeaveRegister;
use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportFile;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Support\RowScope;
use Carbon\CarbonInterface;

/**
 * الإجازات — the leave register as a file (HR's home and the Excel files, its
 * design §6.4).
 *
 * ⚠️ The reason the employee wrote is not in it, and is not to be added: it
 * can be medical, and a file travels further than a page.
 */
final class LeaveExport
{
    public function __construct(
        private readonly LeaveRegister $register,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @param  array<string, mixed>  $filters  as the register takes them */
    public function file(User $reader, array $filters): ExportFile
    {
        ['from' => $from, 'to' => $to] = $filters;
        $reach = RequestRowScopes::forUser($reader, 'leave.requests.view');
        ['rows' => $rows, 'summary' => $summary] = $this->register->whole($reader, $filters);

        return new ExportFile(
            key: 'leave',
            title: 'الإجازات',
            sheet: 'الإجازات',
            fileName: "الإجازات-{$from}-{$to}.xlsx",
            period: PeopleFilterWords::range($from, $to),
            wholeCompany: $reach->isUnrestricted(),
            filters: $this->words($filters, $reach),
            totals: [
                ['الطلبات', $summary['requests']],
                ['الموظفون', $summary['employees']],
                ['الأيام', $summary['days']],
                ['الأيام المحسومة من الرصيد', $summary['deducted_days']],
                ['الأعذار', $summary['excuses']],
            ],
            tables: [[
                'title' => 'حسب النوع',
                'head'  => ['النوع', 'الطلبات', 'الموظفون', 'الأيام'],
                'rows'  => array_map(static fn (array $type): array => [(string) $type['name'], $type['requests'], $type['employees'], $type['days']], $summary['by_type']),
            ]],
            columns: $this->columns(UnitPath::load()),
            rows: $rows->all(),
        );
    }

    /** @return list<ExportColumn> */
    private function columns(UnitPath $units): array
    {
        $timezone = $this->calendar->timezone();
        $day = static fn (?CarbonInterface $at): ?string => $at?->copy()->setTimezone($timezone)->toDateString();

        return [
            ExportColumn::text('الرقم الوظيفي', static fn (LeaveRequest $leave): string => $leave->employee->employee_number),
            ExportColumn::text('الاسم', static fn (LeaveRequest $leave): string => $leave->employee->full_name, 28),
            ...UnitColumns::of($units, static fn (LeaveRequest $leave): mixed => $leave->employee->department_id),
            ExportColumn::text('النوع', static fn (LeaveRequest $leave): string => $leave->type->name_ar, 18),
            ExportColumn::text('المصدر', static fn (LeaveRequest $leave): string => $leave->origin->label(), 20),
            ExportColumn::date('من', static fn (LeaveRequest $leave): string => $leave->start_date->toDateString()),
            ExportColumn::date('إلى', static fn (LeaveRequest $leave): string => $leave->end_date->toDateString()),
            ExportColumn::number('أيام الطلب', static fn (LeaveRequest $leave): mixed => $leave->requested_days, 10),
            ExportColumn::number('الأيام في الفترة', static fn (LeaveRequest $leave): int => $leave->getAttribute('days_in_range'), 10),
            ExportColumn::number('الأيام التقويمية في الفترة', static fn (LeaveRequest $leave): int => $leave->getAttribute('calendar_days_in_range'), 12),
            ExportColumn::yesNo('من الرصيد', static fn (LeaveRequest $leave): bool => (bool) $leave->deducts_balance, 10),
            ExportColumn::text('الحالة', static fn (LeaveRequest $leave): string => $leave->status->label(), 13),
            ExportColumn::date('تاريخ التقديم', static fn (LeaveRequest $leave): ?string => $day($leave->created_at)),
            ExportColumn::date('تاريخ القرار', static fn (LeaveRequest $leave): ?string => $day($leave->decided_at)),
        ];
    }

    /**
     * The status is always among them: without one the register shows the approved.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{0: string, 1: string}>
     */
    private function words(array $filters, RowScope $reach): array
    {
        $both = static fn (string $one, string $many): array => array_values(array_unique(array_map('intval', array_filter([...($filters[$many] ?? []), $filters[$one] ?? null]))));

        $words = [
            ...PeopleFilterWords::of($filters, $reach),
            ['الحالة', implode('، ', array_map(static fn (int $status): string => LeaveStatus::from($status)->label(), $both('status', 'statuses')))],
        ];
        if (($types = $both('leave_type_id', 'leave_type_ids')) !== []) {
            $words[] = ['النوع', LeaveType::withTrashed()->whereKey($types)->orderBy('id')->pluck('name_ar')->join('، ')];
        }
        if (array_key_exists('is_excuse', $filters)) {
            $words[] = ['المصدر', (filter_var($filters['is_excuse'], FILTER_VALIDATE_BOOLEAN) ? LeaveOrigin::HrExcuse : LeaveOrigin::Request)->label()];
        }
        if (($within = PeopleFilterWords::range($filters['date_from'] ?? null, $filters['date_to'] ?? null)) !== null) {
            $words[] = ['تقع في', $within];
        }

        return $words;
    }
}
