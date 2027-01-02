<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Exports;

use App\Modules\Attendance\Services\AttendanceReportService;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Exports\UnitColumns;
use App\Modules\HR\Support\PeopleFilterWords;
use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportFile;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Support\Carbon;

/** الدوام الشهري — the monthly report as a file (HR's home and the Excel files, its design §6.4), by the page's own headings. */
final class MonthlyExport
{
    private const NUMBERS = [
        'expected_days'             => 'الأيام المحسوبة',
        'present_days'              => 'الحضور',
        'on_leave_days'             => 'إجازة',
        'excused_days'              => 'غياب بعذر',
        'excused_deducted_days'     => 'عذر بخصم',
        'excused_not_deducted_days' => 'عذر بلا خصم',
        'absent_days'               => 'غياب',
        'rejected_days'             => 'مرفوض',
        'missing_checkouts'         => 'انصراف مفقود',
        'late_count'                => 'مرات التأخر',
        'late_minutes'              => 'دقائق التأخر',
        'early_departure_count'     => 'مرات الانصراف المبكر',
        'early_departure_minutes'   => 'دقائق الانصراف المبكر',
        'overtime_count'            => 'مرات العمل الإضافي',
        'overtime_minutes'          => 'دقائق العمل الإضافي',
        'short_count'               => 'مرات نقص الساعات',
        'short_minutes'             => 'دقائق نقص الساعات',
        'outside_schedule_count'    => 'خارج الدوام',
        'total_work_hours'          => 'ساعات العمل',
    ];

    public function __construct(private readonly AttendanceReportService $reports) {}

    /** @param  array<string, mixed>  $filters  validated, with `from` and `to` */
    public function file(User $reader, array $filters, ?bool $hasAbsences, ?bool $hasMissingCheckouts, ?string $sort): ExportFile
    {
        // The report takes any date it can read, and a file's name may hold no slash.
        $from = Carbon::parse($filters['from'])->toDateString();
        $to = Carbon::parse($filters['to'])->toDateString();
        $report = $this->reports->monthly($reader, $from, $to, $filters, $hasAbsences, $hasMissingCheckouts, $sort);

        $reach = RequestRowScopes::forUser($reader, 'attendance.records.view');
        $words = PeopleFilterWords::of($filters, $reach);
        if ($hasAbsences !== null) {
            $words[] = ['الغياب', $hasAbsences ? 'لديهم غياب' : 'بلا غياب'];
        }
        if ($hasMissingCheckouts !== null) {
            $words[] = ['الانصراف المفقود', $hasMissingCheckouts ? 'لديهم انصراف مفقود' : 'بلا انصراف مفقود'];
        }

        return new ExportFile(
            key: 'attendance_monthly',
            title: 'الدوام الشهري',
            sheet: 'الدوام الشهري',
            fileName: "الدوام-الشهري-{$from}-{$to}.xlsx",
            period: (string) PeopleFilterWords::range($from, $to),
            wholeCompany: $reach->isUnrestricted(),
            filters: $words,
            totals: [
                ['أيام العمل', $report['working_days']],
                ['محسوب حتى', $report['counted_to'] ?? 'لم يبدأ بعد'],
                ['عدد الموظفين', $report['totals']['employees']],
                ...array_map(static fn (string $key, string $heading): array => [$heading, $report['totals'][$key]], array_keys(self::NUMBERS), self::NUMBERS),
            ],
            tables: [],
            columns: $this->columns(UnitPath::load()),
            rows: $report['rows'],
        );
    }

    /** @return list<ExportColumn> */
    private function columns(UnitPath $units): array
    {
        $number = static fn (string $key, string $heading): ExportColumn => ExportColumn::number($heading, static fn (array $row): int|float|null => $row[$key], 10);

        return [
            ExportColumn::text('الرقم الوظيفي', static fn (array $row): string => $row['employee']['employee_number']),
            ExportColumn::text('الاسم', static fn (array $row): string => $row['employee']['full_name'], 28),
            ...UnitColumns::of($units, static fn (array $row): mixed => $row['department']['id'] ?? null),
            ...array_map($number, array_keys(self::NUMBERS), self::NUMBERS),
            $number('attendance_rate', 'نسبة الحضور (%)'),
        ];
    }
}
