<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\Permission;
use App\Modules\Auth\Models\Role;
use App\Modules\HR\Enums\AssignmentReason;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAssignment;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Models\JobTitle;
use App\Modules\Scheduling\Models\EmployeeWorkSchedule;
use App\Modules\Scheduling\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** POST /api/hr/employees/{employee}/return (end-of-service design §10). */
class ReturnToWorkTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function back(Employee $employee, string $on, array $extra = []): TestResponse
    {
        return $this->postJson("/api/hr/employees/{$employee->id}/return", ['returns_on' => $on, 'department_id' => $employee->department_id, ...$extra]);
    }

    /** Someone whose service ended on a day. */
    private function gone(int $lastDay = -30, array $with = []): Employee
    {
        $employee = $this->leaver($with);
        $this->leftOn($employee, $this->day($lastDay));

        return $employee;
    }

    /** What must not change, row for row. */
    private function past(Employee $employee): array
    {
        return array_map(
            static fn (string $table): array => DB::table($table)->where('employee_id', $employee->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            ['contracts' => 'employee_contracts', 'papers' => 'employee_documents', 'records' => 'employee_separations'],
        );
    }

    public function test_a_return(): void
    {
        $employee = $this->gone(with: ['employment_type' => EmploymentType::Contracted]);
        EmployeeContract::create(['employee_id' => $employee->id, 'kind' => ContractKind::Open, 'starts_on' => '2020-01-01']);
        $this->paper($employee, EmployeeDocumentType::Contract);
        $before = $this->past($employee);
        $first = $employee->assignments()->sole()->getAttributes();
        $unit = $this->unit('إدارة التشغيل');
        $title = JobTitle::create(['name' => 'مشرف موقع']);
        $hr = $this->hr();

        $this->back($employee, $this->day(-3), ['department_id' => $unit->id, 'job_title_id' => $title->id, 'employment_type' => EmploymentType::Tenured->value])
            ->assertOk()
            ->assertJsonPath('message', 'أُعيد الموظف إلى العمل.')
            ->assertJsonPath('data', ['employee_id' => $employee->id, 'hire_date' => $this->day(-3), 'account' => ['id' => $employee->user->id, 'is_active' => false]]);

        $employee->refresh();
        $this->assertSame(
            [EmployeeStatus::Active, $this->day(-3), null, $unit->id, $title->id, EmploymentType::Tenured],
            [$employee->status, $employee->hire_date->toDateString(), $employee->termination_date, $employee->department_id, $employee->job_title_id, $employee->employment_type],
        );
        $this->assertSame($first, EmployeeAssignment::query()->findOrFail($first['id'])->getAttributes());
        $second = $employee->currentAssignment()->sole();
        $this->assertSame(
            [2, AssignmentReason::Hire, $this->day(-3), $unit->id, $title->id],
            [$employee->assignments()->count(), $second->reason, $second->from_date->toDateString(), $second->department_id, $second->job_title_id],
        );
        $this->assertSame($before, $this->past($employee));
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => $employee->getMorphClass(), 'auditable_id' => $employee->id, 'event' => 'updated', 'user_id' => $hr->id]);
    }

    public function test_the_account_waits(): void
    {
        $employee = $this->gone();
        $without = $this->gone();
        $without->user()->forceDelete();
        $this->hr();

        $this->back($employee, $this->day())->assertOk();
        $this->assertFalse($employee->user->fresh()->is_active);
        $employee->user->forceFill(['password' => 'Waiting-1234'])->save();
        $this->postJson('/api/auth/login', ['login' => $employee->user->email, 'password' => 'Waiting-1234'])->assertForbidden();
        $this->back($without, $this->day())->assertOk()->assertJsonPath('data.account', null);
    }

    public function test_what_is_left_out_is_kept(): void
    {
        $title = JobTitle::create(['name' => 'سائق']);
        $employee = $this->gone(with: ['job_title_id' => $title->id, 'organizational_grade' => 3, 'employment_type' => EmploymentType::Collective]);
        $this->hr();

        $this->back($employee, $this->day())->assertOk();

        $employee->refresh();
        $this->assertSame([$title->id, 3, EmploymentType::Collective], [$employee->job_title_id, $employee->organizational_grade, $employee->employment_type]);
        $this->assertSame([$title->id, 3], [$employee->currentAssignment()->sole()->job_title_id, $employee->currentAssignment()->sole()->organizational_grade]);
    }

    public function test_the_date(): void
    {
        $this->at('2026-06-10 00:30');   // still the 9th in UTC
        $gone = function (): Employee {
            $employee = $this->leaver();
            $this->leftOn($employee, '2026-05-31');

            return $employee;
        };
        $this->hr();

        $this->back($gone(), '2026-05-31')->assertUnprocessable()->assertJsonValidationErrors(['returns_on' => 'تاريخ العودة يجب أن يكون بعد 2026-05-31.']);
        $this->back($gone(), '2026-06-11')->assertUnprocessable()->assertJsonValidationErrors(['returns_on' => 'تاريخ العودة لا يكون في المستقبل.']);
        $this->back($gone(), '')->assertUnprocessable()->assertJsonValidationErrors('returns_on');
        $this->back($gone(), '2026-06-01', ['department_id' => null])->assertUnprocessable()->assertJsonValidationErrors('department_id');
        $this->back($gone(), '2026-06-01')->assertOk();
        $this->back($gone(), '2026-06-10')->assertOk();
    }

    /**
     * A late approval leaves postings past the last day: the return may be on
     * the day after it all the same, and no two postings share a day.
     */
    public function test_postings_past_the_last_day_give_way(): void
    {
        $employee = $this->gone(-30);
        $post = fn (int $from, int $to): int => DB::table('employee_assignments')->insertGetId(['employee_id' => $employee->id, 'from_date' => $this->day($from), 'to_date' => $this->day($to), 'reason' => AssignmentReason::Transfer->value]);
        DB::table('employee_assignments')->where('employee_id', $employee->id)->update(['to_date' => $this->day(-21)]);
        $post(-20, -20);
        $this->hr();

        $this->getJson("/api/hr/employees/{$employee->id}/separations")->assertJsonPath('data.return.earliest', $this->day(-29));
        $this->back($employee, $this->day(-30))->assertUnprocessable()->assertJsonValidationErrors(['returns_on' => "تاريخ العودة يجب أن يكون بعد {$this->day(-30)}."]);
        $this->back($employee, $this->day(-29))->assertOk();
        $this->assertSame([['2020-01-01', $this->day(-30)], [$this->day(-29), null]], $this->postings($employee));

        // The first last day is then corrected to one before a posting of that period, and the return to one before it too.
        $other = $this->gone(-30);
        DB::table('employee_assignments')->insert(['employee_id' => $other->id, 'from_date' => $this->day(-35), 'to_date' => $this->day(-30), 'reason' => AssignmentReason::Transfer->value]);
        DB::table('employee_assignments')->where('employee_id', $other->id)->whereDate('from_date', '2020-01-01')->update(['to_date' => $this->day(-36)]);
        $this->back($other, $this->day(-10))->assertOk();
        $this->patchJson('/api/hr/separations/'.$other->separations()->sole()->id, ['last_day' => $this->day(-40)])->assertOk();
        $this->actingAsAdmin();
        $this->putJson("/api/hr/employees/{$other->id}", ['hire_date' => $this->day(-39)])->assertOk();
        $this->assertSame([['2020-01-01', $this->day(-40)], [$this->day(-39), null]], $this->postings($other));
    }

    /** Someone entered as already gone, with no hire date, is posted from the day they were entered. */
    public function test_someone_entered_as_already_gone(): void
    {
        $employee = Employee::factory()->create(['hire_date' => null, 'status' => EmployeeStatus::Terminated, 'department_id' => $this->unit('وحدة قديمة')->id]);
        $this->hr();
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(-400)])->assertCreated();

        $this->back($employee, $this->day(-3))->assertOk();
        $this->assertSame([[$this->day(-3), null]], $this->postings($employee));
    }

    /** @return list<array{0: string, 1: ?string}> from and to, oldest first */
    private function postings(Employee $employee): array
    {
        return $employee->assignments()->reorder()->orderBy('from_date')->get()
            ->map(static fn (EmployeeAssignment $one): array => [$one->from_date->toDateString(), $one->to_date?->toDateString()])->all();
    }

    public function test_who_may_not_be_returned(): void
    {
        $this->hr();
        $here = $this->leaver();
        $this->back($here, $this->day())->assertConflict()->assertJsonPath('message', 'هذا الموظف على رأس عمله.');
        $this->separationOf($here, $this->day(5));
        $this->back($here, $this->day())->assertConflict();

        $unknown = $this->leaver(['status' => EmployeeStatus::Terminated]);
        $this->back($unknown, $this->day())->assertConflict()->assertJsonPath('message', 'أكمِل سبب انتهاء خدمته وآخر يوم عمل أولاً.');
        $this->postJson("/api/hr/employees/{$unknown->id}/separations", ['reason' => 1, 'last_day' => $this->day(-90)])->assertCreated();
        $this->back($unknown, $this->day())->assertOk();

        $deleted = $this->gone();
        $deleted->delete();
        $this->back($deleted, $this->day())->assertNotFound();
    }

    public function test_who_may_return_them(): void
    {
        $employee = $this->gone();
        $elsewhere = $this->unit('وحدة أخرى');

        $this->actingAsScopedUser(['hr.employees.view', 'hr.employees.update'], ScopeType::Company);
        $this->back($employee, $this->day())->assertForbidden();
        $this->hr([], ScopeType::Unit, $elsewhere->id);
        $this->back($employee, $this->day())->assertForbidden();
        $this->hr([], ScopeType::Unit, $employee->department_id);
        $this->back($employee, $this->day(), ['department_id' => $elsewhere->id])->assertForbidden();

        $this->hr(employee: $employee);
        $this->back($employee, $this->day())->assertForbidden();
        $employee->user()->forceDelete();
        $this->actingAsAdmin()->update(['employee_id' => $employee->id]);
        $this->back($employee, $this->day())->assertForbidden();
        $this->assertSame(EmployeeStatus::Terminated, $employee->fresh()->status);

        $this->hr([], ScopeType::Unit, $employee->department_id);
        $this->back($employee, $this->day())->assertOk();
    }

    public function test_the_grade_is_a_pay_field(): void
    {
        $employee = $this->gone(with: ['organizational_grade' => 2]);
        $url = "/api/hr/employees/{$employee->id}/separations";

        $this->hr();
        $this->assertArrayNotHasKey('organizational_grade', $this->getJson($url)->json('data.return'));
        $this->back($employee, $this->day(), ['organizational_grade' => 4])->assertUnprocessable()->assertJsonValidationErrors('organizational_grade');
        $this->back($employee, $this->day(), ['organizational_grade' => null])->assertUnprocessable();

        // Pay in one of the two units is not enough, whichever it is.
        $elsewhere = $this->unit('وحدة ثانية');
        foreach ([$employee->department_id, $elsewhere->id] as $unitId) {
            $pay = Role::create(['name' => "pay-{$unitId}"]);
            $pay->permissions()->sync(Permission::query()->where('name', 'hr.employees.viewSalary')->pluck('id'));
            $this->hr()->roles()->attach($pay->id, ['scope_type' => ScopeType::Unit->value, 'scope_department_id' => $unitId]);
            $this->back($employee, $this->day(), ['department_id' => $elsewhere->id, 'organizational_grade' => 4])->assertUnprocessable()->assertJsonValidationErrors('organizational_grade');
        }

        $this->hr(['hr.employees.viewSalary']);
        $this->getJson($url)->assertJsonPath('data.return.organizational_grade', 2);
        $this->back($employee, $this->day(), ['organizational_grade' => 4])->assertOk();
        $this->assertSame(4, $employee->fresh()->organizational_grade);
    }

    public function test_a_second_return_is_refused(): void
    {
        $employee = $this->gone();
        $this->hr();

        $this->back($employee, $this->day(-1))->assertOk();
        $this->back($employee, $this->day())->assertConflict();
        $this->assertSame([2, $this->day(-1)], [$employee->assignments()->count(), $employee->fresh()->hire_date->toDateString()]);
    }

    public function test_the_old_unit_is_not_theirs_again(): void
    {
        [$unit, $employee, $next] = $this->managerLeaving($this->day(-2));
        $this->artisan('hr:separations-close');
        $this->hr();

        $this->back($employee, $this->day())->assertOk();
        $this->assertSame($next->id, $unit->fresh()->manager_id);
    }

    public function test_leaving_a_second_time(): void
    {
        $gm = $this->gm();
        $employee = $this->gone(-30);
        $this->hr();
        $this->back($employee, $this->day(-10))->assertOk();
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(-20)])
            ->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(-1)])->assertCreated();
        $step = EmployeeSeparation::query()->open()->sole()->approval->steps->sole();

        $this->actingAs($gm);
        $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/approve")->assertOk();

        $this->assertSame(
            [['2020-01-01', $this->day(-30)], [$this->day(-10), $this->day(-1)]],
            $employee->separations()->inState(SeparationStatus::Closed)->orderBy('id')->get()->map(static fn ($one): array => [$one->starts_on->toDateString(), $one->last_day->toDateString()])->all(),
        );
        $this->assertSame([EmployeeStatus::Terminated, $this->day(-1)], [$employee->fresh()->status, $employee->fresh()->termination_date->toDateString()]);
    }

    public function test_what_the_form_starts_from(): void
    {
        $title = JobTitle::create(['name' => 'محاسب']);
        $employee = $this->gone(with: ['job_title_id' => $title->id, 'employment_type' => EmploymentType::Tenured]);
        $hr = $this->hr();
        $form = fn (Employee $of): TestResponse => $this->getJson("/api/hr/employees/{$of->id}/separations")->assertOk();

        $form($employee)->assertJsonPath('data.return', [
            'earliest'        => $this->day(-29),
            'department'      => ['id' => $employee->department_id, 'name' => $employee->department->name],
            'job_title'       => ['id' => $title->id, 'name' => 'محاسب'],
            'employment_type' => EmploymentType::Tenured->value,
            'schedule'        => null,
            'account'         => ['id' => $employee->user->id, 'is_active' => false],
        ]);

        // The schedule they had is theirs again (plan R1); a unit since dissolved is asked for anew.
        $schedule = WorkSchedule::createWithDays(['code' => 'OLD', 'name' => 'دوام قديم', 'kind' => 1, 'cycle_days' => 7], array_fill(0, 7, null));
        EmployeeWorkSchedule::create(['employee_id' => $employee->id, 'work_schedule_id' => $schedule->id, 'from_date' => $this->day(), 'created_by' => $hr->id]);
        DB::table('departments')->where('id', $employee->department_id)->update(['deleted_at' => now()]);
        $form($employee)->assertJsonPath('data.return.schedule', ['id' => $schedule->id, 'name' => 'دوام قديم'])->assertJsonPath('data.return.department', null);

        $form($this->leaver())->assertJsonPath('data.return', null);
        $form($this->leaver(['status' => EmployeeStatus::Terminated]))->assertJsonPath('data.return', null);
    }
}
