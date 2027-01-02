<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\Leave\Enums\LeaveStatus;
use App\Modules\Leave\Models\LeaveRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Leave\Concerns\LeaveFixtures;
use Tests\TestCase;

/** GET /api/leave/requests/export (HR's home and the Excel files, its design §6.4). */
class LeaveExportTest extends TestCase
{
    use LeaveFixtures;
    use ReadsExports;
    use RefreshDatabase;

    private const URL = '/api/leave/requests/export?from=2026-06-01&to=2026-06-30';

    private const PAGE = '/api/leave/requests?from=2026-06-01&to=2026-06-30&per_page=50';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->buildLeaveTree();
    }

    /** @param  array<string, mixed>  $with */
    private function leave(Employee $employee, string $start, string $end, array $with = [], string $type = 'annual'): LeaveRequest
    {
        return LeaveRequest::factory()->forType($type)->approved()->create(['employee_id' => $employee->id, 'start_date' => $start, 'end_date' => $end, ...$with]);
    }

    private function reader(): void
    {
        $this->actingAsScopedUser(['leave.requests.view'], ScopeType::Company);
    }

    public function test_it_holds_the_whole_register_in_its_order(): void
    {
        foreach (range(1, 18) as $n) {
            $this->leave($this->people['staff'], "2026-06-{$n}", "2026-06-{$n}", ['requested_days' => 1]);
        }
        $this->leave($this->people['bStaff'], '2026-05-28', '2026-06-03', ['requested_days' => 6], 'emergency');
        LeaveRequest::factory()->excuse()->create(['employee_id' => $this->people['bStaff']->id, 'start_date' => '2026-06-09', 'end_date' => '2026-06-09', 'requested_days' => 1]);
        $this->leave($this->people['staff'], '2026-06-21', '2026-06-22', ['status' => LeaveStatus::Pending]);
        $this->reader();

        $file = $this->export(self::URL.'&sort=-start_date&per_page=5&page=2');
        $page = $this->getJson(self::PAGE.'&sort=-start_date')->assertOk();

        $this->assertCount(20, $page->json('data'));
        $this->assertSame(
            array_map(static fn (array $row): array => [$row['employee']['employee_number'], 'date:'.$row['start_date'], $row['days_in_range'], $row['calendar_days_in_range'], $row['requested_days']], $page->json('data')),
            array_map(static fn (array $row): array => [$row['الرقم الوظيفي'], $row['من'], $row['الأيام في الفترة'], $row['الأيام التقويمية في الفترة'], $row['أيام الطلب']], $file['rows']),
        );

        $summary = $this->summaryOf($file);
        $of = $page->json('summary');
        foreach ([
            ['الطلبات', $of['requests']], ['الموظفون', $of['employees']], ['الأيام', $of['days']], ['الأيام المحسومة من الرصيد', $of['deducted_days']], ['الأعذار', $of['excuses']],
            ['الحالة', 'معتمدة'], ['من 2026-06-01 إلى 2026-06-30'],
            ...array_map(static fn (array $type): array => [$type['name'], $type['requests'], $type['employees'], $type['days']], $of['by_type']),
        ] as $line) {
            $this->assertContains($line, $summary);
        }
        $this->assertSame('الإجازات-2026-06-01-2026-06-30.xlsx', $file['name']);
    }

    public function test_what_a_row_says(): void
    {
        $leave = $this->leave($this->people['staff'], '2026-05-31', '2026-06-02', ['requested_days' => 3, 'decided_at' => Carbon::parse('2026-05-20 12:00:00'), 'created_at' => Carbon::parse('2026-05-18 12:00:00')]);
        $this->reader();

        $this->assertSame([
            'الرقم الوظيفي' => $this->people['staff']->employee_number, 'الاسم' => $this->people['staff']->full_name, 'الإدارة' => 'إدارة أ', 'القسم' => 'قسم أ-1', 'المكتب' => '',
            'النوع' => $leave->type->name_ar, 'المصدر' => 'طلب موظف', 'من' => 'date:2026-05-31', 'إلى' => 'date:2026-06-02',
            'أيام الطلب' => 3, 'الأيام في الفترة' => 2, 'الأيام التقويمية في الفترة' => 2, 'من الرصيد' => $leave->deducts_balance ? 'نعم' : 'لا',
            'الحالة' => 'معتمدة', 'تاريخ التقديم' => 'date:2026-05-18', 'تاريخ القرار' => 'date:2026-05-20',
        ], $this->export(self::URL)['rows'][0]);
    }

    public function test_the_reason_is_not_in_the_file(): void
    {
        $this->leave($this->people['staff'], '2026-06-10', '2026-06-11', ['reason' => 'عملية جراحية', 'shortening_reason' => 'سبب القطع']);
        $this->reader();

        $file = $this->export(self::URL);

        $this->assertCount(1, $file['rows']);
        $this->assertStringNotContainsString('جراحية', $file['text']);
        $this->assertStringNotContainsString('سبب القطع', $file['text']);
    }

    public function test_a_request_after_midnight_keeps_its_day(): void
    {
        $this->travelTo(Carbon::parse('2026-06-10 00:30:00', app(AttendanceCalendar::class)->timezone()));
        $this->leave($this->people['staff'], '2026-06-12', '2026-06-13');
        $this->reader();

        $row = $this->export(self::URL)['rows'][0];

        $this->assertSame(['date:2026-06-10', 'date:2026-06-10'], [$row['تاريخ التقديم'], $row['تاريخ القرار']]);
    }

    public function test_someone_who_has_since_left_is_there(): void
    {
        $this->leave($this->people['staff'], '2026-06-10', '2026-06-11');
        $this->leave($this->people['bStaff'], '2026-06-12', '2026-06-12');
        $this->people['staff']->update(['status' => EmployeeStatus::Terminated]);
        $this->people['bStaff']->delete();
        $this->reader();

        $numbers = array_column($this->export(self::URL)['rows'], 'الرقم الوظيفي');

        $this->assertSame(array_column(array_column($this->getJson(self::PAGE)->json('data'), 'employee'), 'employee_number'), $numbers);
        $this->assertContains($this->people['staff']->employee_number, $numbers);
    }

    public function test_the_filters(): void
    {
        $annual = $this->leave($this->people['staff'], '2026-06-10', '2026-06-11', ['status' => LeaveStatus::Pending, 'decided_at' => null]);
        $this->leave($this->people['staff'], '2026-06-12', '2026-06-12', [], 'emergency');
        $this->reader();

        $file = $this->export(self::URL."&statuses=1,3&leave_type_id={$annual->leave_type_id}&is_excuse=0&department_id={$this->units['a']->id}&date_from=2026-06-09");

        $this->assertSame([['قيد الاعتماد', '']], array_map(static fn (array $row): array => [$row['الحالة'], $row['تاريخ القرار']], $file['rows']));
        foreach ([['الحالة', 'قيد الاعتماد، مرفوضة'], ['النوع', $annual->type->name_ar], ['المصدر', 'طلب موظف'], ['الوحدة', 'إدارة أ وما تحتها'], ['تقع في', 'من 2026-06-09']] as $line) {
            $this->assertContains($line, $this->summaryOf($file));
        }
        $this->assertContains(['المصدر', 'عذر من الموارد البشرية'], $this->summaryOf($this->export(self::URL.'&is_excuse=1')));
    }

    public function test_who_may_and_how_far(): void
    {
        $this->leave($this->people['staff'], '2026-06-10', '2026-06-11');
        $this->leave($this->people['bStaff'], '2026-06-12', '2026-06-12');
        $this->reader();
        $this->getJson('/api/leave/requests/export?from=2025-01-01&to=2026-06-30')
            ->assertUnprocessable()->assertJsonValidationErrors(['to' => 'نطاق السجل طويل جداً (الحد الأقصى 366 يوماً).']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'hr_report_exported']);

        $this->actingAsScopedUser(['leave.requests.view'], ScopeType::Unit, $this->units['b']->id);
        $file = $this->export(self::URL);
        $this->assertSame([$this->people['bStaff']->employee_number], array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertStringContainsString('ضمن الوحدات المسموحة لمُصدِّر الملف.', $file['text']);
        $this->assertSame('leave', json_decode((string) DB::table('audit_logs')->where('event', 'hr_report_exported')->sole()->new_values, true)['report']);

        $this->actingAsPerson($this->people['staff']);
        $this->getJson(self::URL)->assertForbidden();
    }
}
