<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\JobTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\HR\Separations\SeparationFixtures;
use Tests\TestCase;

/** GET /api/hr/separations/export (HR's home and the Excel files, its design §6.4). */
class SeparationsExportTest extends TestCase
{
    use ReadsExports;
    use RefreshDatabase;
    use SeparationFixtures;

    private const URL = '/api/hr/separations/export';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_it_holds_the_whole_list_in_its_order(): void
    {
        foreach (range(1, 18) as $n) {
            $this->leftOn($this->leaver(), "2026-05-{$n}");
        }
        foreach (range(1, 3) as $n) {
            $this->separationOf($this->leaver(), "2026-07-0{$n}", ['status' => SeparationStatus::Pending]);
        }
        $this->hr();

        foreach (['closed' => 18, 'pending' => 3] as $state => $many) {
            $file = $this->export(self::URL."?state={$state}&per_page=5&page=2");
            $list = array_column(array_column($this->getJson("/api/hr/separations?per_page=50&state={$state}")->json('data'), 'employee'), 'employee_number');
            $this->assertCount($many, $list);
            $this->assertSame($list, array_column($file['rows'], 'الرقم الوظيفي'));
        }
    }

    public function test_each_period_has_its_own_dates(): void
    {
        $employee = $this->returned('2025-12-31', '2026-02-01');
        $this->leftOn($employee, '2026-05-31');
        $this->hr();

        $rows = $this->export(self::URL.'?state=closed')['rows'];

        $this->assertSame(
            [['date:2026-02-01', 'date:2026-05-31', ''], ['date:2020-01-01', 'date:2025-12-31', 'date:2026-02-01']],
            array_map(static fn (array $row): array => [$row['تاريخ التعيين'], $row['آخر يوم عمل'], $row['تاريخ العودة']], $rows),
        );
    }

    /** `starts_on` is written at the closing, so a refused one is placed by its last day. */
    public function test_a_refusal_from_an_earlier_period(): void
    {
        $employee = $this->returned('2025-12-31', '2026-02-01');
        $this->separationOf($employee, '2025-06-30', ['status' => SeparationStatus::Rejected]);
        $this->separationOf($employee, '2026-04-30', ['status' => SeparationStatus::Rejected]);
        $this->hr();

        $rows = array_column($this->export(self::URL.'?state=rejected')['rows'], 'تاريخ التعيين', 'آخر يوم عمل');

        $this->assertSame(['date:2026-04-30' => 'date:2026-02-01', 'date:2025-06-30' => 'date:2020-01-01'], $rows);
    }

    public function test_what_a_row_says(): void
    {
        $unit = $this->unit('المشاريع');
        $title = JobTitle::create(['name' => 'محاسب']);
        $employee = $this->leaver(['department_id' => $unit->id, 'job_title_id' => $title->id]);
        $this->separationOf($employee, '2026-06-30', ['reason' => SeparationReason::Transfer, 'company' => '=شركة']);
        $back = $this->returned('2025-12-31', '2026-02-01');
        $this->separationOf($back, '2026-07-30');
        $this->hr();

        $rows = $this->export(self::URL.'?state=approved')['rows'];

        $this->assertSame([
            'الرقم الوظيفي' => $employee->employee_number, 'الاسم' => $employee->full_name, 'الإدارة' => 'المشاريع', 'القسم' => '', 'المكتب' => '', 'المسمى الوظيفي' => 'محاسب',
            'تاريخ التعيين' => 'date:2020-01-01', 'آخر يوم عمل' => 'date:2026-06-30', 'السبب' => 'نقل إلى شركة شقيقة', 'الشركة' => '=شركة', 'الحالة' => 'معتمد', 'تاريخ العودة' => '',
        ], $rows[0]);
        $this->assertSame('date:2026-02-01', $rows[1]['تاريخ التعيين']);
    }

    public function test_my_own_is_not_there(): void
    {
        $me = $this->leaver();
        $this->separationOf($me, '2026-06-30');
        $this->hr(employee: $me);

        $this->assertSame([], $this->export(self::URL.'?state=approved')['rows']);
    }

    public function test_the_title_says_the_tab(): void
    {
        $gone = $this->leaver(['status' => EmployeeStatus::Terminated, 'termination_date' => '2026-03-31']);
        $this->hr();

        foreach ([
            ''                  => ['إنهاء الخدمة، بانتظار الاعتماد', 'إنهاء-الخدمة-بانتظار-الاعتماد-2026-06-15.xlsx'],
            '?state=approved'   => ['إنهاء الخدمة، معتمد', 'إنهاء-الخدمة-معتمد-2026-06-15.xlsx'],
            '?state=closed'     => ['المغادرون', 'المغادرون-2026-06-15.xlsx'],
            '?state=rejected'   => ['إنهاء الخدمة، مرفوض', 'إنهاء-الخدمة-مرفوض-2026-06-15.xlsx'],
            '?state=cancelled'  => ['إنهاء الخدمة، ملغى', 'إنهاء-الخدمة-ملغى-2026-06-15.xlsx'],
            '?state=unrecorded' => ['المغادرون بلا سبب مسجل', 'المغادرون-بلا-سبب-مسجل-2026-06-15.xlsx'],
        ] as $query => [$title, $name]) {
            $file = $this->export(self::URL.$query);
            $this->assertContains([$title], $this->summaryOf($file), $query);
            $this->assertSame($name, $file['name']);
        }
        $this->assertSame(
            [$gone->employee_number, 'date:2020-01-01', 'date:2026-03-31', '', '', ''],
            [$file['rows'][0]['الرقم الوظيفي'], $file['rows'][0]['تاريخ التعيين'], $file['rows'][0]['آخر يوم عمل'], $file['rows'][0]['السبب'], $file['rows'][0]['الحالة'], $file['rows'][0]['تاريخ العودة']],
        );
    }

    public function test_the_summary(): void
    {
        $unit = $this->unit('المشاريع');
        $this->leftOn($this->leaver(['department_id' => $unit->id]), '2026-05-03');
        $this->leftOn($this->leaver(['department_id' => $unit->id]), '2026-05-04', ['reason' => SeparationReason::Retirement]);
        $this->leftOn($this->leaver(['department_id' => $this->unit('المالية')->id]), '2026-05-05');
        $this->leftOn($this->leaver(['department_id' => $unit->id]), '2026-04-05');
        $this->hr();

        $summary = $this->summaryOf($this->export(self::URL.'?state=closed&from=2026-05-01&to=2026-05-31'));
        foreach ([['آخر يوم عمل', 'من 2026-05-01 إلى 2026-05-31'], ['العدد', 3], ['استقالة', 2], ['تقاعد', 1], ['الإدارة', 'العدد'], ['المشاريع', 2], ['المالية', 1]] as $line) {
            $this->assertContains($line, $summary);
        }

        $words = $this->summaryOf($this->export(self::URL."?state=closed&reason=5&department_id={$unit->id}&search=أ"));
        foreach ([['السبب', 'تقاعد'], ['الوحدة', 'المشاريع وما تحتها'], ['البحث', 'أ']] as $line) {
            $this->assertContains($line, $words);
        }
    }

    public function test_a_scoped_reader_and_one_without_it(): void
    {
        $unit = $this->unit('المشاريع');
        $near = $this->leaver(['department_id' => $unit->id]);
        $this->leftOn($near, '2026-05-03');
        $this->leftOn($this->leaver(), '2026-05-04');
        $this->hr([], ScopeType::Unit, $unit->id);

        $file = $this->export(self::URL.'?state=closed');

        $this->assertSame([$near->employee_number], array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertStringContainsString('ضمن الوحدات المسموحة لمُصدِّر الملف.', $file['text']);
        $this->assertSame('separations', json_decode((string) DB::table('audit_logs')->where('event', 'hr_report_exported')->sole()->new_values, true)['report']);

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
        $this->getJson(self::URL)->assertForbidden();
    }

    /** Brought forward: cancelled and recorded again, then closed, and they came back. */
    public function test_a_last_day_between_two_periods_belongs_to_the_one_before(): void
    {
        $this->travelTo('2026-10-01 10:00:00');
        $employee = $this->leaver();
        $this->separationOf($employee, '2026-06-30', ['status' => SeparationStatus::Cancelled]);
        $this->leftOn($employee, '2026-06-15');
        $this->backOn($employee, '2026-09-01');
        $this->hr();

        $row = $this->export(self::URL.'?state=cancelled')['rows'][0];

        $this->assertSame(['date:2020-01-01', 'date:2026-06-30'], [$row['تاريخ التعيين'], $row['آخر يوم عمل']]);
    }

    /** Reading the audit log is not reading who is leaving, least of all one's own. */
    public function test_the_audit_row_does_not_tell_someone_they_are_leaving(): void
    {
        $employee = $this->leaver();
        $this->separationOf($employee, '2026-06-30', ['status' => SeparationStatus::Pending]);
        $this->hr();
        $this->assertCount(1, $this->export(self::URL."?state=pending&search={$employee->employee_number}")['rows']);
        $id = DB::table('audit_logs')->where('event', 'hr_report_exported')->value('id');

        $employee->user()->forceDelete();
        $this->actingAsScopedUser(['auth.audit.view', 'auth.audit.viewValues'], ScopeType::Company, employeeId: $employee->id);
        $seen = $this->getJson("/api/auth/audit-logs/{$id}")->assertOk();

        $this->assertStringNotContainsString($employee->employee_number, (string) $seen->getContent());
        $this->assertSame(
            ['report' => 'separations', 'filters' => ['state' => 'pending', 'search' => true], 'with_salary' => false, 'with_identity' => false],
            $seen->json('data.new_values'),
        );
    }
}
