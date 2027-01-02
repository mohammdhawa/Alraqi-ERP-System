<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Modules\Attendance\Enums\AttendanceRecordStatus;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Attendance\Concerns\AttendanceTree;
use Tests\Feature\Attendance\Concerns\FakesApprovedLeave;
use Tests\Feature\Attendance\Concerns\PinsADayOff;
use Tests\TestCase;

/** GET /api/attendance/report/monthly/export (HR's home and the Excel files, its design §6.4). */
class MonthlyExportTest extends TestCase
{
    use AttendanceTree;
    use FakesApprovedLeave;
    use PinsADayOff;
    use ReadsExports;
    use RefreshDatabase;

    private const URL = '/api/attendance/report/monthly/export?from=2026-06-01&to=2026-06-30';

    private const PAGE = '/api/attendance/report/monthly?from=2026-06-01&to=2026-06-30';

    /** The page's headings (AttendanceMonthly.jsx), and the keys they show. */
    private const NUMBERS = [
        'الأيام المحسوبة'        => 'expected_days',
        'الحضور'                 => 'present_days',
        'إجازة'                  => 'on_leave_days',
        'غياب بعذر'              => 'excused_days',
        'عذر بخصم'               => 'excused_deducted_days',
        'عذر بلا خصم'            => 'excused_not_deducted_days',
        'غياب'                   => 'absent_days',
        'مرفوض'                  => 'rejected_days',
        'انصراف مفقود'           => 'missing_checkouts',
        'مرات التأخر'            => 'late_count',
        'دقائق التأخر'           => 'late_minutes',
        'مرات الانصراف المبكر'   => 'early_departure_count',
        'دقائق الانصراف المبكر'  => 'early_departure_minutes',
        'مرات العمل الإضافي'     => 'overtime_count',
        'دقائق العمل الإضافي'    => 'overtime_minutes',
        'مرات نقص الساعات'       => 'short_count',
        'دقائق نقص الساعات'      => 'short_minutes',
        'خارج الدوام'            => 'outside_schedule_count',
        'ساعات العمل'            => 'total_work_hours',
        'نسبة الحضور (%)'        => 'attendance_rate',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-25 12:00:00');
        $this->pinEveryDayWorking();
        $this->buildTree();
        $this->actingAsScopedUser(['attendance.records.view'], ScopeType::Company);
    }

    public function test_every_number_is_the_page_s(): void
    {
        $this->checkIn($this->people['a'], '2026-06-21 09:40:00');
        $this->checkOut($this->people['a'], '2026-06-21 15:00:00', ['work_hours' => 5.33]);
        $this->checkIn($this->people['a'], '2026-06-22 08:30:00');
        $this->checkOut($this->people['a'], '2026-06-22 18:00:00', ['work_hours' => 9.5]);
        $this->checkIn($this->people['a1'], '2026-06-20 09:00:00');
        $this->grantLeave($this->people['a1'], '2026-06-23', '2026-06-24');

        $file = $this->export(self::URL);
        $page = $this->getJson(self::PAGE)->assertOk()->json('data');

        $this->assertSame(['الرقم الوظيفي', 'الاسم', 'الإدارة', 'القسم', 'المكتب', ...array_keys(self::NUMBERS)], $file['head']);
        $this->assertSame(array_column(array_column($page['rows'], 'employee'), 'employee_number'), array_column($file['rows'], 'الرقم الوظيفي'));
        foreach ($page['rows'] as $at => $row) {
            foreach (self::NUMBERS as $heading => $key) {
                $this->assertEquals($row[$key] ?? '', $file['rows'][$at][$heading], "{$heading} {$at}");
                $this->assertIsNotString($row[$key] === null ? 0 : $file['rows'][$at][$heading], $heading);
            }
        }
        $a1 = array_column($file['rows'], null, 'الرقم الوظيفي')[$this->people['a1']->employee_number];
        $this->assertSame(['إدارة أ', 'قسم أ-1', ''], [$a1['الإدارة'], $a1['القسم'], $a1['المكتب']]);

        $summary = $this->summaryOf($file);
        $this->assertContains(['الدوام الشهري'], $summary);
        $this->assertContains(['من 2026-06-01 إلى 2026-06-30'], $summary);
        $this->assertContains(['أيام العمل', $page['working_days']], $summary);
        $this->assertContains(['محسوب حتى', 'date:2026-06-25'], $summary);
        $this->assertContains(['عدد الموظفين', $page['totals']['employees']], $summary);
        foreach (array_diff(self::NUMBERS, ['attendance_rate']) as $heading => $key) {
            $this->assertContainsEquals([$heading, $page['totals'][$key]], $summary, $heading);
        }
        $this->assertSame('الدوام-الشهري-2026-06-01-2026-06-30.xlsx', $file['name']);
    }

    public function test_it_holds_the_whole_list_in_its_order(): void
    {
        foreach (range(1, 20) as $n) {
            User::factory()->create(['employee_id' => Employee::factory()->create(['department_id' => $this->units['a']->id])->id]);
        }
        $this->checkIn($this->people['a'], '2026-06-21 09:00:00');

        $file = $this->export(self::URL.'&sort=-present_days');

        $this->assertCount(23, $file['rows']);
        $this->assertSame($this->people['a']->employee_number, $file['rows'][0]['الرقم الوظيفي']);
    }

    public function test_the_filters(): void
    {
        $this->checkIn($this->people['a'], '2026-06-21 09:00:00', ['status' => AttendanceRecordStatus::MissingCheckout]);

        $file = $this->export(self::URL."&department_id={$this->units['a']->id}&has_absences=1&has_missing_checkouts=1&employee_ids={$this->people['a']->id}");

        $this->assertSame([$this->people['a']->employee_number], array_column($file['rows'], 'الرقم الوظيفي'));
        foreach ([['الوحدة', 'إدارة أ وما تحتها'], ['الموظف', $this->people['a']->full_name], ['الغياب', 'لديهم غياب'], ['الانصراف المفقود', 'لديهم انصراف مفقود']] as $line) {
            $this->assertContains($line, $this->summaryOf($file));
        }
        $this->assertContains(['الغياب', 'بلا غياب'], $this->summaryOf($this->export(self::URL.'&has_absences=0')));
    }

    /** The page takes any date it can read; a name may hold no slash. */
    public function test_a_month_and_a_date_written_otherwise(): void
    {
        $name = 'الدوام-الشهري-2026-06-01-2026-06-30.xlsx';
        $this->assertSame($name, $this->export('/api/attendance/report/monthly/export?month=6&year=2026')['name']);
        $this->assertSame($name, $this->export('/api/attendance/report/monthly/export?from=2026/06/01&to=2026/06/30')['name']);
        $this->assertContains(['محسوب حتى', 'لم يبدأ بعد'], $this->summaryOf($this->export('/api/attendance/report/monthly/export?month=8&year=2026')));
    }

    public function test_who_may_and_how_far(): void
    {
        $this->getJson('/api/attendance/report/monthly/export?from=2026-01-01&to=2026-06-30')
            ->assertUnprocessable()->assertJsonValidationErrors(['to' => 'النطاق الزمني المحدد طويل جداً (الحد الأقصى ٩٢ يوماً).']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'hr_report_exported']);

        $this->actingAsScopedUser(['attendance.records.view'], ScopeType::Unit, $this->units['b']->id);
        $file = $this->export(self::URL);
        $this->assertSame([$this->people['b']->employee_number], array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertStringContainsString('ضمن الوحدات المسموحة لمُصدِّر الملف.', $file['text']);
        $this->assertSame('attendance_monthly', json_decode((string) DB::table('audit_logs')->where('event', 'hr_report_exported')->sole()->new_values, true)['report']);

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
        $this->getJson(self::URL)->assertForbidden();
    }

    /** A filter takes any id, so the summary must not put a name to one out of reach. */
    public function test_someone_out_of_reach_is_not_named(): void
    {
        $gone = Employee::factory()->named('هاني الراحل')->create(['department_id' => $this->units['a']->id]);
        $gone->delete();
        $ids = implode('&', array_map(static fn (int $id): string => "employee_ids[]={$id}", [$this->people['a']->id, $this->people['b']->id, $gone->id, 999999]));
        $this->actingAsScopedUser(['attendance.records.view', 'leave.requests.view'], ScopeType::Unit, $this->units['b']->id);

        foreach ([self::URL, '/api/leave/requests/export?from=2026-06-01&to=2026-06-30'] as $url) {
            $file = $this->export("{$url}&{$ids}");

            $this->assertContains(['الموظف', $this->people['b']->full_name.'، غير متاح لك'], $this->summaryOf($file));
            $this->assertStringNotContainsString($this->people['a']->full_name, $file['text']);
            $this->assertStringNotContainsString('الراحل', $file['text']);
        }
    }
}
