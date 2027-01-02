<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Home;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\Leave\Enums\LeaveStatus;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Models\AdministrativeRequestType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HR\Separations\SeparationFixtures;
use Tests\TestCase;

/** GET /api/hr/home (HR's home, its design §4). 2026-06-15 is a Monday; the office works 09:00–16:00, Fridays off. */
class HrHomeTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private const ALL = [
        'hr.employees.view', 'hr.separations.manage', 'attendance.records.view', 'hr.contracts.manage',
        'hr.papers.manage', 'hr.requests.view', 'approvals.view',
    ];

    private Department $division;

    private Department $section;

    private Department $hrUnit;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-06-15 10:00:00');

        $this->division = $this->unit('المشاريع');
        $this->section = Department::create(['name' => 'قسم التنفيذ', 'level' => 3, 'parent_id' => $this->division->id]);
        $this->hrUnit = $this->unit('الموارد البشرية');
        $this->hrUnit->update(['code' => 'HR', 'manager_id' => $this->leaver(['department_id' => $this->hrUnit->id])->id]);
    }

    /** One of everything the page counts, in each of the two units. */
    private function company(): void
    {
        EmployeePaperRequirement::create(['type' => EmployeeDocumentType::GraduationCertificate, 'for_everyone' => true]);

        foreach ([$this->section, $this->unit('المالية')] as $unit) {
            $in = ['department_id' => $unit->id];
            $contract = fn (Employee $of, string $to): EmployeeContract => EmployeeContract::create(['employee_id' => $of->id, 'kind' => ContractKind::Short, 'starts_on' => '2025-06-01', 'ends_on' => $to]);

            $contract($ending = $this->leaver([...$in, 'employment_type' => EmploymentType::Contracted]), '2026-06-25');
            $contract($ended = $this->leaver([...$in, 'employment_type' => EmploymentType::Contracted]), '2026-06-10');
            $this->leaver([...$in, 'employment_type' => EmploymentType::Contracted]);   // no contract at all
            $this->leaver([...$in, 'hire_date' => '2026-06-01', 'employment_type' => EmploymentType::Tenured]);
            $this->leaver([...$in, 'status' => EmployeeStatus::Suspended]);
            $this->leftOn($this->leaver($in), '2026-06-10');
            $this->leftOn($this->leaver($in), '2026-05-31');
            $unrecorded = $this->leaver($in);
            DB::table('employees')->where('id', $unrecorded->id)->update(['status' => 3, 'termination_date' => '2026-06-08']);

            AttendanceRecord::factory()->checkIn()->create(['employee_id' => $ending->id, 'recorded_at' => '2026-06-15 09:00:00']);
            $this->leaveOf($ended, '2026-06-15', '2026-06-15', LeaveStatus::Approved);

            $this->paper($ending, EmployeeDocumentType::GraduationCertificate, ['expires_at' => '2026-06-01']);
            $this->paper($ended, EmployeeDocumentType::GraduationCertificate, ['expires_at' => '2026-06-20']);
            $this->uploadOf($ending, EmployeeDocumentType::GraduationCertificate);

            $hrManager = $this->hrUnit->manager;
            $type = AdministrativeRequestType::query()->where('key', RequestKind::General)->sole();
            $this->waitsFor(AdministrativeRequest::create(['employee_id' => $ending->id, 'type_id' => $type->id, 'type_name' => $type->name, 'text' => 'نص']), $hrManager);
            $this->waitsFor(AdministrativeRequest::create(['employee_id' => $ended->id, 'type_id' => $type->id, 'type_name' => $type->name, 'text' => 'نص']), $this->approver());
            $this->waitsFor($this->leaveOf($ending, '2026-07-01', '2026-07-02', LeaveStatus::Pending), $hrManager);
            $this->waitsFor($this->leaveOf($ended, '2026-07-01', '2026-07-02', LeaveStatus::Pending), $this->approver());
        }
    }

    /** @return array<string, mixed> */
    private function home(): array
    {
        return $this->getJson('/api/hr/home')->assertOk()->json('data');
    }

    /** @param  list<string>  $permissions */
    private function reads(array $permissions = self::ALL, ?Department $unit = null): User
    {
        return $this->actingAsScopedUser($permissions, $unit === null ? ScopeType::Company : ScopeType::Unit, $unit?->id);
    }

    /** Every number, and the address it opens. */
    public function test_every_number_agrees_with_the_list_it_opens(): void
    {
        $this->company();

        foreach ([null, $this->division] as $unit) {
            $seen = [];
            foreach (['2026-06-15 10:00:00', '2026-06-15 17:00:00'] as $now) {
                $this->travelTo($now);
                $this->reads(unit: $unit);
                $home = $this->home();
                $month = "from={$home['month_from']}&to={$home['date']}";

                foreach ([
                    'employees.total'                    => '/api/hr/employees?employed=1',
                    'employees.suspended'                => '/api/hr/employees?status=2',
                    'employees.joined'                   => "/api/hr/employees?hired_from={$home['month_from']}&hired_to={$home['date']}",
                    'employees.left'                     => "/api/hr/separations?state=closed&{$month}",
                    'employees.left_unrecorded'          => "/api/hr/separations?state=unrecorded&{$month}",
                    'attendance.not_yet'                 => '/api/attendance/absent-today?state=not_yet',
                    'attendance.absent'                  => '/api/attendance/absent-today',
                    'attendance.on_leave'                => '/api/leave/on-leave',
                    'attendance.last_working_day.absent' => "/api/attendance/absent-today?date={$home['attendance']['last_working_day']['date']}",
                    'contracts.ending'                   => '/api/hr/contracts?state=ending',
                    'contracts.ended'                    => '/api/hr/contracts?state=ended',
                    'contracts.missing'                  => '/api/hr/contracts?state=missing',
                    'papers.missing'                     => '/api/hr/paper-status?state=missing',
                    'papers.expired'                     => '/api/hr/paper-status?state=expired',
                    'papers.expiring'                    => '/api/hr/paper-status?state=expiring',
                    'waiting.papers'                     => '/api/hr/paper-uploads',
                    'waiting.requests'                   => '/api/requests?with_hr=1',
                    'waiting.leave'                      => '/api/approvals?subject_type=leave_request&with_hr=1',
                ] as $number => $address) {
                    $this->assertSame($this->getJson($address)->assertOk()->json('meta.total'), data_get($home, $number), "{$number} at {$now}");
                    $seen[$number] = max($seen[$number] ?? 0, data_get($home, $number));
                }
                $present = $this->getJson('/api/attendance/report')->assertOk()->json('data.summary.present');
                $this->assertSame($present, $home['attendance']['present']);
                $seen['attendance.present'] = max($seen['attendance.present'] ?? 0, $present);

                foreach ($home['employees']['table']['rows'] as $row) {
                    $address = "/api/hr/employees?employed=1&department_id={$row['unit']['id']}".($row['with_sub_units'] ? '&with_sub_units=1' : '');
                    $this->assertSame($row['total'], $this->getJson($address)->assertOk()->json('meta.total'), $row['unit']['name']);
                }
                $this->assertSame($home['employees']['total'], $home['employees']['table']['totals']['total']);

                foreach (['employees', 'attendance', 'contracts', 'papers', 'waiting'] as $card) {
                    $this->assertSame($unit === null, $home[$card]['whole_company'], $card);
                }
            }
            $this->assertNotContains(0, $seen, 'every number was put to the test: '.json_encode($seen));
        }
    }

    public function test_the_day_and_the_month(): void
    {
        $this->reads();
        $home = $this->home();

        $this->assertSame('2026-06-15', $home['date']);
        $this->assertSame('2026-06-01', $home['month_from']);
        $this->assertStringStartsWith('2026-06-15T10:00:00', $home['as_of']);
        $this->assertSame('2026-06-14', $home['attendance']['last_working_day']['date']);
    }

    public function test_a_line_without_its_permission_is_absent(): void
    {
        foreach ([
            'hr.employees.view'     => ['employees' => ['whole_company', 'total', 'suspended', 'joined', 'table']],
            'hr.separations.manage' => ['employees' => ['whole_company', 'left', 'left_unrecorded']],
            'hr.contracts.manage'   => ['contracts' => ['whole_company', 'ending', 'ended', 'missing']],
            'hr.papers.manage'      => ['papers' => ['whole_company', 'required_set', 'missing', 'expired', 'expiring'], 'waiting' => ['whole_company', 'papers']],
            'hr.requests.view'      => ['waiting' => ['whole_company', 'hr_manager', 'requests']],
        ] as $permission => $cards) {
            $this->reads([$permission]);
            $home = Arr::except($this->home(), ['as_of', 'date', 'month_from']);

            $this->assertSame($cards, array_map(array_keys(...), $home), $permission);
        }

        $this->reads(['hr.employees.view', 'attendance.records.view', 'approvals.view']);
        $home = $this->home();
        $this->assertSame(['whole_company', 'present', 'not_yet', 'on_leave', 'absent', 'last_working_day'], array_keys($home['attendance']));
        $this->assertSame(['whole_company', 'hr_manager', 'leave'], array_keys($home['waiting']));
    }

    public function test_attendance_alone_does_not_open_it(): void
    {
        $this->reads(['attendance.records.view', 'approvals.view']);
        $this->getJson('/api/hr/home')->assertForbidden()->assertJsonPath('message', 'ليس لديك الصلاحيات الكافية لتنفيذ هذا الإجراء.');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/hr/home')->assertUnauthorized();
    }

    public function test_nothing_required_yet(): void
    {
        $this->leaver();
        $this->reads();

        $papers = $this->home()['papers'];
        $this->assertFalse($papers['required_set']);
        $this->assertNull($papers['missing']);
        $this->assertSame(0, $papers['expired']);
    }

    public function test_a_vacant_hr_post(): void
    {
        $this->company();
        $this->hrUnit->update(['manager_id' => null]);
        $this->reads();

        $waiting = $this->home()['waiting'];
        $this->assertFalse($waiting['hr_manager']);
        $this->assertNull($waiting['requests']);
        $this->assertNull($waiting['leave']);
        $this->assertSame(2, $waiting['papers']);
    }

    public function test_odd_moments(): void
    {
        $this->company();
        $this->reads();

        foreach (['2026-06-15 06:00:00', '2026-06-19 11:00:00', '2026-06-01 00:00:30', '2026-06-20 10:00:00'] as $now) {
            $this->travelTo($now);
            $this->home();
        }
        $this->assertSame('2026-06-18', $this->home()['attendance']['last_working_day']['date']);

        $this->travelTo('2026-06-19 11:00:00');   // a Friday
        $this->assertSame([0, 0], [$this->home()['attendance']['not_yet'], $this->home()['attendance']['absent']]);
    }

    public function test_a_card_names_the_part_it_covers(): void
    {
        $user = $this->reads(['hr.employees.view']);
        $narrow = $this->reads(['hr.separations.manage'], $this->division);
        $user->roles()->attach($narrow->roles()->first()->id, ['scope_type' => ScopeType::Unit->value, 'scope_department_id' => $this->division->id]);
        $this->actingAs($user->refresh(), 'sanctum');

        $this->assertFalse($this->home()['employees']['whole_company'], 'the total is of everyone, who left is not');
    }

    public function test_the_queries_do_not_grow(): void
    {
        EmployeePaperRequirement::create(['type' => EmployeeDocumentType::GraduationCertificate, 'for_everyone' => true]);
        $this->reads();
        $add = function (int $many): void {
            for ($i = 0; $i < $many; $i++) {
                $one = $this->leaver(['department_id' => $this->section->id, 'employment_type' => EmploymentType::Contracted]);
                EmployeeContract::create(['employee_id' => $one->id, 'kind' => ContractKind::Short, 'starts_on' => '2025-06-01', 'ends_on' => '2026-06-25']);
                $this->paper($one, EmployeeDocumentType::GraduationCertificate, ['expires_at' => '2026-06-20']);
                AttendanceRecord::factory()->checkIn()->create(['employee_id' => $one->id, 'recorded_at' => '2026-06-15 09:00:00']);
                $this->leaveOf($one, '2026-06-15', '2026-06-15', LeaveStatus::Approved);
            }
        };
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->home();

            return count(DB::getQueryLog());
        };

        $add(5);
        $queries();
        $few = $queries();
        $add(35);

        $this->assertSame($few, $queries());
    }
}
