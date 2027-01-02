<?php

declare(strict_types=1);

namespace App\Modules\HR\Exports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Enums\ActivityType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\JobTitle;
use App\Modules\HR\Policies\EmployeePolicy;
use App\Modules\HR\Resources\EmployeeResource;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Services\EmployeeService;
use App\Modules\HR\Support\Headcount;
use App\Modules\HR\Support\PeopleFilterWords;
use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportFile;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Support\RowScope;
use Closure;
use Illuminate\Support\Collection;

/**
 * الموظفون — the employees list as a file (design §6.3, §6.4).
 *
 * Pay and identity follow EmployeeResource's gates, and its constants: the
 * columns are there only for a reader who holds the permission, and a row it
 * does not reach says so. A column added here for a gated field belongs in one
 * of the two gated lists.
 */
final class EmployeesExport
{
    public function __construct(
        private readonly EmployeeService $employees,
        private readonly EmployeePolicy $policy,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @param  array<string, mixed>  $filters  validated */
    public function file(User $reader, array $filters, ?string $sort): ExportFile
    {
        $scope = $this->policy->listScope($reader, $filters, $sort);
        $people = $this->employees->whole($scope, $filters, $sort);
        $units = UnitPath::load();

        return new ExportFile(
            key: 'employees',
            title: 'الموظفون',
            sheet: 'الموظفون',
            fileName: "الموظفون-{$this->calendar->today()}.xlsx",
            period: null,
            wholeCompany: $scope->isUnrestricted(),
            filters: $this->words($filters, $scope),
            totals: $this->totals($people),
            tables: [self::headcount($people, $units)],
            columns: [
                ...$this->open($reader, $units),
                ...$this->gated($reader, EmployeeResource::VIEW_IDENTITY, [
                    ExportColumn::text('رقم الهوية', static fn (Employee $one): ?string => $one->national_id),
                ]),
                ...$this->gated($reader, EmployeeResource::VIEW_SALARY, $this->pay()),
            ],
            rows: $people->all(),
        );
    }

    /** @return list<ExportColumn> */
    private function open(User $reader, UnitPath $units): array
    {
        $text = static fn (string $field): Closure => static fn (Employee $one): mixed => $one->{$field};
        $label = static fn (string $field): Closure => static fn (Employee $one): ?string => $one->{$field}?->label();
        $day = static fn (string $field): Closure => static fn (Employee $one): ?string => $one->{$field}?->toDateString();

        return [
            ExportColumn::text('الرقم الوظيفي', $text('employee_number')),
            ExportColumn::text('الاسم', $text('full_name'), 28),
            ExportColumn::text('اللقب', $text('nickname')),
            ExportColumn::text('اسم الأم', $text('mother_name')),
            ExportColumn::text('الجنس', $label('gender'), 8),
            ExportColumn::date('تاريخ الميلاد', $day('birth_date')),
            ExportColumn::text('مكان الميلاد', $text('birth_place')),
            ExportColumn::text('الجنسية', $text('nationality'), 12),
            ExportColumn::text('الجنسية الثانية', $text('second_nationality'), 12),
            ExportColumn::text('محافظة الأصل', $label('origin_governorate'), 12),
            ExportColumn::text('محافظة الإقامة', $label('residence_governorate'), 12),
            ExportColumn::text('الحالة الاجتماعية', $label('marital_status'), 12),
            ExportColumn::number('عدد الزوجات', $text('wives_count'), 9),
            ExportColumn::number('عدد الأبناء', $text('sons_count'), 9),
            ExportColumn::number('عدد البنات', $text('daughters_count'), 9),
            ExportColumn::text('الهاتف', $text('phone')),
            ExportColumn::text('الهاتف الثاني', $text('phone_secondary')),
            ExportColumn::text('البريد الإلكتروني', $text('email'), 26),
            ExportColumn::text('العنوان', $text('address'), 28),
            ExportColumn::yesNo('الخدمة العسكرية', $text('did_military_service')),
            ExportColumn::date('تاريخ التسريح', $day('military_discharge_date')),
            ExportColumn::text('المرحلة الدراسية', $label('education_level')),
            ExportColumn::text('المؤهل', $text('qualification')),
            ExportColumn::text('الاختصاص', $text('specialization'), 20),
            ExportColumn::date('تاريخ التخرج', $day('graduation_date')),
            ...UnitColumns::of($units, static fn (Employee $one): mixed => $one->department_id),
            ExportColumn::text('المسمى الوظيفي', static fn (Employee $one): ?string => $one->jobTitle?->name, 22),
            ExportColumn::text('المدير المباشر', static fn (Employee $one): ?string => $one->resolvedManager()?->full_name, 24),
            ExportColumn::text('نوع التوظيف', $label('employment_type'), 13),
            ExportColumn::text('مكان العمل', $text('workplace')),
            ExportColumn::date('تاريخ التعيين', $day('hire_date')),
            // Their own is not theirs to read here, as on the list.
            ExportColumn::date('تاريخ انتهاء الخدمة', static fn (Employee $one): ?string => EmployeeSeparations::isOwn($reader, (int) $one->getKey()) ? null : $one->termination_date?->toDateString()),
            ExportColumn::text('الحالة', $label('status'), 13),
        ];
    }

    /** @return list<ExportColumn> */
    private function pay(): array
    {
        $plain = static fn (string $field): Closure => static fn (Employee $one): mixed => $one->{$field};
        $label = static fn (string $field): Closure => static fn (Employee $one): ?string => $one->{$field}?->label();

        return [
            ExportColumn::text('نوع النشاط', $label('activity_type'), 12),
            ExportColumn::number('الدرجة التنظيمية', $plain('organizational_grade')),
            ExportColumn::number('مستوى الخبرة', $plain('experience_level')),
            ExportColumn::text('الرتبة الهندسية', $label('engineering_rank')),
            ExportColumn::number('سنوات الخبرة الصناعية', $plain('industrial_experience_years')),
            ExportColumn::yesNo('تعويض خطورة', $plain('has_hazard_pay')),
            ExportColumn::yesNo('تعويض ندرة', $plain('has_scarcity_pay')),
            ExportColumn::yesNo('تعويض ازدواج وظيفي', $plain('has_dual_role_pay')),
            ExportColumn::number('درجة التميّز', $plain('distinction_grade')),
            ExportColumn::text('نظام الراتب', $label('salary_mode')),
            ExportColumn::number('الراتب المتفق عليه', $plain('agreed_salary'), 16),
            ExportColumn::text('حساب الشام كاش', $plain('sham_cash_account'), 20),
            ExportColumn::text('مكان الراتب', $plain('payroll_location'), 20),
        ];
    }

    /**
     * @param  list<ExportColumn>  $columns
     * @return list<ExportColumn> none for a reader without the permission
     */
    private function gated(User $reader, string $permission, array $columns): array
    {
        if (! $reader->hasPermission($permission)) {
            return [];
        }
        $scope = RequestRowScopes::forUser($reader, $permission);
        $reaches = static fn (Employee $one): bool => $scope->covers($one->department_id === null ? null : (int) $one->department_id);

        return array_map(static fn (ExportColumn $column): ExportColumn => $column->onlyWhere($reaches), $columns);
    }

    /**
     * @param  Collection<int, Employee>  $people
     * @return list<array{0: string, 1: int}>
     */
    private function totals(Collection $people): array
    {
        $totals = [['عدد الموظفين', $people->count()]];
        foreach (EmployeeStatus::cases() as $status) {
            if (($many = $people->where('status', $status)->count()) > 0) {
                $totals[] = [$status->label(), $many];
            }
        }

        return $totals;
    }

    /**
     * @param  Collection<int, Employee>  $people
     * @return array{title: string, head: list<string>, rows: list<list<string|int>>}
     */
    private static function headcount(Collection $people, UnitPath $units): array
    {
        $table = Headcount::of($people, $units);

        return [
            'title' => 'الموظفون حسب الإدارة ونوع التوظيف',
            'head'  => ['الإدارة', ...array_column($table['types'], 'label'), 'المجموع'],
            'rows'  => [
                ...array_map(static fn (array $row): array => [$row['unit']['name'] ?? 'بلا وحدة', ...$row['counts'], $row['total']], $table['rows']),
                ['المجموع', ...$table['totals']['counts'], $table['totals']['total']],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{0: string, 1: string}>
     */
    private function words(array $filters, RowScope $reach): array
    {
        $isOn = static fn (string $key): bool => filter_var($filters[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
        $lines = [
            'الموظفون'       => $isOn('employed') ? 'الحاليون' : null,
            'الحالة'         => isset($filters['status']) ? EmployeeStatus::from((int) $filters['status'])->label() : null,
            'نوع النشاط'     => isset($filters['activity_type']) ? ActivityType::from((int) $filters['activity_type'])->label() : null,
            'نوع التوظيف'    => isset($filters['employment_type']) ? EmploymentType::from((int) $filters['employment_type'])->label() : null,
            'المسمى الوظيفي' => isset($filters['job_title_id']) ? JobTitle::query()->whereKey($filters['job_title_id'])->value('name') : null,
            'تاريخ التعيين'  => PeopleFilterWords::range($filters['hired_from'] ?? null, $filters['hired_to'] ?? null),
            'الحساب'         => isset($filters['has_account']) ? ($isOn('has_account') ? 'له حساب فعّال' : 'بلا حساب فعّال') : null,
        ];
        $lines = array_filter($lines, static fn (?string $word): bool => $word !== null);

        return [...array_map(null, array_keys($lines), array_values($lines)), ...PeopleFilterWords::of($filters, $reach, $isOn('with_sub_units'))];
    }
}
