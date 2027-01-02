<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\Permission;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\SalaryMode;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\JobTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GET /api/hr/employees/export (HR's home and the Excel files, its design §6.3, §6.4). */
class EmployeesExportTest extends TestCase
{
    use ReadsExports;
    use RefreshDatabase;

    private const URL = '/api/hr/employees/export';

    private const OPEN = [
        'الرقم الوظيفي', 'الاسم', 'اللقب', 'اسم الأم', 'الجنس', 'تاريخ الميلاد', 'مكان الميلاد', 'الجنسية', 'الجنسية الثانية',
        'محافظة الأصل', 'محافظة الإقامة', 'الحالة الاجتماعية', 'عدد الزوجات', 'عدد الأبناء', 'عدد البنات', 'الهاتف', 'الهاتف الثاني',
        'البريد الإلكتروني', 'العنوان', 'الخدمة العسكرية', 'تاريخ التسريح', 'المرحلة الدراسية', 'المؤهل', 'الاختصاص', 'تاريخ التخرج',
        'الإدارة', 'القسم', 'المكتب', 'المسمى الوظيفي', 'المدير المباشر', 'نوع التوظيف', 'مكان العمل', 'تاريخ التعيين', 'تاريخ انتهاء الخدمة', 'الحالة',
    ];

    private const PAY = [
        'نوع النشاط', 'الدرجة التنظيمية', 'مستوى الخبرة', 'الرتبة الهندسية', 'سنوات الخبرة الصناعية', 'تعويض خطورة', 'تعويض ندرة',
        'تعويض ازدواج وظيفي', 'درجة التميّز', 'نظام الراتب', 'الراتب المتفق عليه', 'حساب الشام كاش', 'مكان الراتب',
    ];

    private Department $division;

    private Department $section;

    private Department $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:05:00');

        $top = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->division = Department::create(['name' => 'المشاريع', 'level' => 2, 'parent_id' => $top->id]);
        $this->section = Department::create(['name' => 'قسم التنفيذ', 'level' => 3, 'parent_id' => $this->division->id]);
        $this->other = Department::create(['name' => 'المالية', 'level' => 2, 'parent_id' => $top->id]);
    }

    /** @param  array<string, mixed>  $with */
    private function paid(Department $unit, string $id, array $with = []): Employee
    {
        return Employee::factory()->create([
            'department_id' => $unit->id, 'national_id' => $id, 'salary_mode' => SalaryMode::from(2), 'agreed_salary' => "{$id}.50",
            'sham_cash_account' => str_pad($id, 16, '0', STR_PAD_LEFT), 'payroll_location' => "مكان {$id}", ...$with,
        ]);
    }

    public function test_it_holds_the_whole_list_in_its_order(): void
    {
        foreach (range(1, 20) as $n) {
            Employee::factory()->create(['department_id' => $this->section->id, 'hire_date' => "2026-01-{$n}", 'status' => $n > 17 ? EmployeeStatus::Suspended : EmployeeStatus::Active]);
        }
        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
        $query = "status=1&sort=-hire_date&department_id={$this->division->id}&with_sub_units=1";

        $file = $this->export(self::URL.'?'.$query.'&per_page=5&page=2');

        $list = array_column($this->getJson('/api/hr/employees?per_page=50&'.$query)->json('data'), 'employee_number');
        $this->assertCount(17, $list);
        $this->assertSame($list, array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertSame('الموظفون-2026-06-15.xlsx', $file['name']);
        $this->assertSame(['الملخص', 'الموظفون'], $file['sheets']);
    }

    public function test_what_a_row_says(): void
    {
        $head = Employee::factory()->named('مدير المشاريع')->create(['department_id' => $this->division->id]);
        $this->division->update(['manager_id' => $head->id]);
        $title = JobTitle::create(['name' => 'محاسب']);
        Employee::factory()->named('=سامي أحمد العلي')->create([
            'employee_number' => '912345678', 'department_id' => $this->section->id, 'job_title_id' => $title->id, 'hire_date' => '2026-02-03',
            'phone' => '0944000111', 'sons_count' => 2, 'employment_type' => EmploymentType::Tenured, 'birth_date' => '1990-05-06', 'did_military_service' => true,
        ]);
        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);

        $row = $this->export(self::URL.'?search=912345678')['rows'][0];

        foreach ([
            'الرقم الوظيفي' => '912345678', 'الاسم' => '=سامي أحمد العلي', 'الهاتف' => '0944000111', 'عدد الأبناء' => 2,
            'تاريخ الميلاد' => 'date:1990-05-06', 'تاريخ التعيين' => 'date:2026-02-03', 'الخدمة العسكرية' => 'نعم',
            'الإدارة' => 'المشاريع', 'القسم' => 'قسم التنفيذ', 'المكتب' => '', 'المسمى الوظيفي' => 'محاسب', 'المدير المباشر' => 'مدير المشاريع',
            'نوع التوظيف' => 'مثبت', 'الحالة' => 'نشط', 'تاريخ انتهاء الخدمة' => '',
        ] as $heading => $value) {
            $this->assertSame($value, $row[$heading], $heading);
        }
    }

    public function test_without_the_permissions_the_columns_are_not_there(): void
    {
        $this->paid($this->section, '77001122');
        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);

        $file = $this->export(self::URL);

        $this->assertSame(self::OPEN, $file['head']);
        $this->assertStringNotContainsString('77001122', $file['text']);
        $this->assertOnRecord(salary: false, identity: false);
    }

    public function test_with_them_they_are(): void
    {
        $this->paid($this->section, '77001122');
        $this->actingAsScopedUser(['hr.employees.view', 'hr.employees.viewSalary', 'hr.employees.viewIdentity'], ScopeType::Company);

        $file = $this->export(self::URL.'?department_id='.$this->section->id);

        $this->assertSame([...self::OPEN, 'رقم الهوية', ...self::PAY], $file['head']);
        $this->assertSame(
            ['رقم الهوية' => '77001122', 'الراتب المتفق عليه' => 77001122.5, 'حساب الشام كاش' => '0000000077001122', 'مكان الراتب' => 'مكان 77001122'],
            array_intersect_key($file['rows'][0], array_flip(['رقم الهوية', 'الراتب المتفق عليه', 'حساب الشام كاش', 'مكان الراتب'])),
        );
        $this->assertOnRecord(salary: true, identity: true);
    }

    public function test_salary_out_of_reach_is_not_in_the_file(): void
    {
        $near = $this->paid($this->section, '77001122');
        $far = $this->paid($this->other, '88003344');
        $homeless = $this->paid($this->other, '99005566', ['department_id' => null]);
        $this->paidOver($this->section, own: $far);

        $file = $this->export(self::URL);

        $rows = array_column($file['rows'], null, 'الرقم الوظيفي');
        $this->assertSame(77001122.5, $rows[$near->employee_number]['الراتب المتفق عليه']);
        foreach ([$far, $homeless] as $one) {
            $withheld = array_intersect_key($rows[$one->employee_number], array_flip(['رقم الهوية', ...self::PAY]));
            $this->assertSame(['غير متاح لك'], array_values(array_unique($withheld)));
        }
        foreach (['88003344', '99005566'] as $id) {
            $this->assertStringNotContainsString($id, $file['text']);
        }
    }

    public function test_filtering_by_a_salary_field_without_it_is_refused(): void
    {
        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);

        $this->getJson(self::URL.'?activity_type=1')->assertUnprocessable();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'hr_report_exported']);
    }

    public function test_my_own_end_of_service_is_empty(): void
    {
        $gone = ['department_id' => $this->section->id, 'termination_date' => '2026-06-30'];
        $me = Employee::factory()->create($gone);
        $other = Employee::factory()->create($gone);
        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company, employeeId: $me->id);

        $ends = array_column($this->export(self::URL)['rows'], 'تاريخ انتهاء الخدمة', 'الرقم الوظيفي');

        $this->assertSame('', $ends[$me->employee_number]);
        $this->assertSame('date:2026-06-30', $ends[$other->employee_number]);
    }

    public function test_the_summary(): void
    {
        $title = JobTitle::create(['name' => 'محاسب']);
        Employee::factory()->count(2)->create(['department_id' => $this->section->id, 'employment_type' => EmploymentType::Tenured, 'job_title_id' => $title->id]);
        Employee::factory()->create(['department_id' => $this->other->id, 'status' => EmployeeStatus::Suspended]);
        $this->actingAsScopedUser(['hr.employees.view', 'hr.employees.viewSalary'], ScopeType::Company);

        $summary = $this->export(self::URL.'?employed=1')['summary'];
        $this->assertContains(['عدد الموظفين', 3], $this->trimmed($summary));
        $this->assertContains(['نشط', 2], $this->trimmed($summary));
        $this->assertContains(['موقوف', 1], $this->trimmed($summary));
        $this->assertContains(['الإدارة', 'متعاقد', 'يحتاج تثبيت', 'جماعة', 'مثبت', 'غير محدد', 'المجموع'], $summary);
        $this->assertContains(['المشاريع', 0, 0, 0, 2, 0, 2], $summary);
        $this->assertContains(['المجموع', 0, 0, 0, 2, 1, 3], $summary);
        $this->assertContains(['الموظفون', 'الحاليون'], $this->trimmed($summary));

        $words = $this->trimmed($this->export(self::URL.'?'.http_build_query([
            'status' => 1, 'activity_type' => 1, 'employment_type' => 4, 'department_id' => $this->division->id, 'with_sub_units' => 1,
            'job_title_id' => $title->id, 'hired_from' => '2026-01-01', 'has_account' => 0, 'search' => 'أحمد',
        ]))['summary']);
        foreach ([
            ['الحالة', 'نشط'], ['نوع النشاط', 'هندسي'], ['نوع التوظيف', 'مثبت'], ['الوحدة', 'المشاريع وما تحتها'], ['المسمى الوظيفي', 'محاسب'],
            ['تاريخ التعيين', 'من 2026-01-01'], ['الحساب', 'بلا حساب فعّال'], ['البحث', 'أحمد'],
        ] as $line) {
            $this->assertContains($line, $words);
        }

        $this->assertContains(['الوحدة', 'المشاريع'], $this->trimmed($this->export(self::URL.'?department_id='.$this->division->id)['summary']));
        $this->assertContains(['تاريخ التعيين', 'من 2026-01-01 إلى 2026-02-01'], $this->trimmed($this->export(self::URL.'?hired_from=2026-01-01&hired_to=2026-02-01')['summary']));
        $this->assertContains(['تاريخ التعيين', 'حتى 2026-02-01'], $this->trimmed($this->export(self::URL.'?hired_to=2026-02-01')['summary']));
    }

    public function test_a_scoped_reader(): void
    {
        $near = Employee::factory()->create(['department_id' => $this->section->id]);
        Employee::factory()->create(['department_id' => $this->other->id]);
        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Unit, $this->division->id);

        $file = $this->export(self::URL);

        $this->assertSame([$near->employee_number], array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertStringContainsString('ضمن الوحدات المسموحة لمُصدِّر الملف.', $file['text']);
    }

    public function test_no_permission(): void
    {
        $this->actingAsScopedUser(['hr.employees.viewSalary'], ScopeType::Company);

        $this->getJson(self::URL)->assertForbidden();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'hr_report_exported']);
    }

    public function test_the_queries_do_not_grow(): void
    {
        $this->actingAsScopedUser(['hr.employees.view', 'hr.employees.viewSalary', 'hr.employees.viewIdentity'], ScopeType::Company);
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->export(self::URL);

            return count(DB::getQueryLog());
        };
        Employee::factory()->count(3)->create(['department_id' => $this->section->id]);
        $queries();
        $few = $queries();
        Employee::factory()->count(20)->create(['department_id' => $this->section->id]);

        $this->assertSame($few, $queries());
    }

    /**
     * @param  list<list<mixed>>  $summary
     * @return list<list<mixed>>
     */
    private function trimmed(array $summary): array
    {
        return array_map(static fn (array $row): array => array_values(array_filter($row, static fn (mixed $cell): bool => $cell !== '')), $summary);
    }

    private function assertOnRecord(bool $salary, bool $identity): void
    {
        $row = json_decode((string) DB::table('audit_logs')->where('event', 'hr_report_exported')->sole()->new_values, true);
        $this->assertSame(['employees', $salary, $identity], [$row['report'], $row['with_salary'], $row['with_identity']]);
    }

    /** The whole company's people, and pay and identity over one unit alone. */
    private function paidOver(Department $unit, Employee $own): User
    {
        $user = $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company, employeeId: $own->id);
        $role = Role::create(['name' => 'pay-'.uniqid()]);
        $role->permissions()->sync(Permission::whereIn('name', ['hr.employees.viewSalary', 'hr.employees.viewIdentity'])->pluck('id'));
        $user->roles()->attach($role->id, ['scope_type' => ScopeType::Unit->value, 'scope_department_id' => $unit->id]);
        PermissionCache::flush();

        return $user;
    }
}
