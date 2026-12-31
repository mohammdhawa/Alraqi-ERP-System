<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Contracts\Approvable;
use App\Modules\Approvals\Enums\Decision;
use App\Modules\Approvals\Enums\RejectionPolicy;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Services\ApprovalService;
use App\Modules\Approvals\Support\ApprovalRoute;
use App\Modules\Approvals\Support\StepDefinition;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\AssignmentReason;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAssignment;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\Leave\Enums\LeaveOrigin;
use App\Modules\Leave\Enums\LeaveStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Scheduling\Enums\ShiftSwapStatus;
use App\Modules\Scheduling\Models\ShiftSwap;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\HR\Papers\PaperFixtures;

/** What the end-of-service tests share. */
trait SeparationFixtures
{
    use PaperFixtures;

    private ?string $began = null;

    /** Counted from the day the test began, whatever the clock says since. */
    protected function day(int $fromToday = 0): string
    {
        $this->began ??= app(AttendanceCalendar::class)->today();

        return Carbon::parse($this->began)->addDays($fromToday)->toDateString();
    }

    /** Sets the clock, in company time. */
    protected function at(string $companyTime): void
    {
        $this->day();
        $this->travelTo(Carbon::parse($companyTime, app(AttendanceCalendar::class)->timezone()));
    }

    /** Someone who works here since 2020, in a unit, with an account. */
    protected function leaver(array $with = []): Employee
    {
        $employee = Employee::factory()->create([
            'hire_date'     => '2020-01-01',
            'department_id' => $with['department_id'] ?? $this->unit('وحدة '.uniqid())->id,
            'status'        => EmployeeStatus::Active,
            ...$with,
        ]);
        $this->accountOf($employee);

        return $employee->refresh();
    }

    protected function accountOf(Employee $employee): User
    {
        return User::factory()->create([
            'employee_id'          => $employee->id,
            'must_change_password' => false,
            'is_active'            => $employee->status !== EmployeeStatus::Terminated,
        ]);
    }

    /** An HR account of an employee's own, acting, that manages the end of service. */
    protected function hr(array $extra = [], ScopeType $scope = ScopeType::Company, ?int $unitId = null, ?Employee $employee = null): User
    {
        $employee?->user()->forceDelete();   // one account each: this one takes its place

        return $this->actingAsScopedUser(
            ['hr.employees.view', 'hr.separations.manage', ...$extra],
            $scope,
            $unitId,
            ($employee ?? Employee::factory()->create())->id,
        );
    }

    /** The account of whoever manages the top unit. */
    protected function gm(): User
    {
        $root = Department::query()->where('level', 1)->first() ?? Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        if ($root->manager_id !== null) {
            return User::query()->where('employee_id', $root->manager_id)->sole();
        }
        $manager = Employee::factory()->create(['department_id' => $root->id]);
        $root->update(['manager_id' => $manager->id]);

        return $this->accountOf($manager);
    }

    /** A record as it stands, معتمد unless said otherwise. */
    protected function separationOf(Employee $employee, string $lastDay, array $extra = []): EmployeeSeparation
    {
        $record = EmployeeSeparation::create([
            'employee_id' => $employee->id,
            'reason'      => SeparationReason::Resignation,
            'last_day'    => $lastDay,
            'status'      => SeparationStatus::Approved,
            'approved_at' => now(),
            ...$extra,
        ]);
        if ($record->status === SeparationStatus::Approved) {
            DB::table('employees')->where('id', $employee->id)->update(['termination_date' => $lastDay]);
            $employee->refresh();
        }

        return $record;
    }

    /** Someone hired on 2020-01-01 whose service ended and who came back: two periods, two postings. */
    protected function returned(string $lastDay, string $back, array $with = []): Employee
    {
        $employee = $this->leaver($with);
        $this->leftOn($employee, $lastDay);
        $this->backOn($employee, $back);

        return $employee;
    }

    /** Their service ended on a day, as a closing leaves it. */
    protected function leftOn(Employee $employee, string $lastDay, array $extra = []): EmployeeSeparation
    {
        $record = $this->separationOf($employee, $lastDay, [
            'status'    => SeparationStatus::Closed,
            'starts_on' => $employee->hire_date?->toDateString(),
            'closed_at' => now(),
            ...$extra,
        ]);
        DB::table('employees')->where('id', $employee->id)->update(['status' => EmployeeStatus::Terminated->value, 'termination_date' => $lastDay]);
        DB::table('employee_assignments')->where('employee_id', $employee->id)->whereNull('to_date')->update(['to_date' => $lastDay]);
        DB::table('users')->where('employee_id', $employee->id)->update(['is_active' => false]);
        $employee->refresh();

        return $record;
    }

    /** Back at work in the unit they left, as a return leaves it; the account waits. */
    protected function backOn(Employee $employee, string $day): void
    {
        DB::table('employees')->where('id', $employee->id)
            ->update(['status' => EmployeeStatus::Active->value, 'hire_date' => $day, 'termination_date' => null]);
        EmployeeAssignment::create([
            'employee_id'   => $employee->id,
            'department_id' => $employee->department_id,
            'job_title_id'  => $employee->job_title_id,
            'from_date'     => $day,
            'reason'        => AssignmentReason::Hire,
        ]);
        $employee->refresh();
    }

    /**
     * Someone who manages a unit and leaves it to another, approved.
     *
     * @return array{0: Department, 1: Employee, 2: Employee} the unit, whoever leaves, and the next manager
     */
    protected function managerLeaving(string $lastDay, array $extra = []): array
    {
        $unit = $this->unit('وحدة '.uniqid());
        $employee = $this->leaver(['department_id' => $unit->id]);
        $unit->update(['manager_id' => $employee->id]);
        $next = $this->leaver();
        $this->separationOf($employee, $lastDay, ['department_id' => $unit->id, 'next_manager_id' => $next->id, 'leave_vacant' => false, ...$extra]);

        return [$unit, $employee, $next];
    }

    /** @return list<array{0: string, 1: ?string}> the type and body of what this account was told of leavings, in order */
    protected function told(User $user): array
    {
        return DB::table('notifications')->where('user_id', $user->id)
            ->where(static fn ($type) => $type->where('type', 'like', 'separation%')->orWhere('type', 'unit.manager_assigned'))
            ->orderBy('id')->get()->map(static fn (object $row): array => [$row->type, $row->body])->all();
    }

    protected function forget(): void
    {
        DB::table('notifications')->delete();
    }

    /** Leave they asked for that nobody has decided, waiting for $approver. */
    protected function undecidedLeave(Employee $employee, ?Employee $approver = null, array $with = []): LeaveRequest
    {
        $leave = $this->leaveOf($employee, $this->day(3), $this->day(4), LeaveStatus::Pending, $with);
        $this->waitsFor($leave, $approver ?? $this->approver());

        return $leave;
    }

    /** An exchange they asked a colleague for that nobody has decided. */
    /** A general request that its first approver has approved, and its second has not. */
    protected function undecidedRequest(Employee $employee): AdministrativeRequest
    {
        $type = AdministrativeRequestType::query()->where('key', RequestKind::General)->sole();
        $request = AdministrativeRequest::create(['employee_id' => $employee->id, 'type_id' => $type->id, 'type_name' => $type->name, 'text' => 'نص']);
        $first = $this->leaver();
        $step = $this->waitsFor($request, $first, $this->approver())->steps->first();
        app(ApprovalService::class)->act($step, $first->user, Decision::Approve);

        return $request;
    }

    protected function undecidedSwap(Employee $employee, ?Employee $partner = null): ShiftSwap
    {
        $swap = ShiftSwap::create([
            'requester_id'        => $employee->id,
            'partner_id'          => ($partner ?? $this->leaver())->id,
            'requester_duty_date' => $this->day(3),
            'partner_duty_date'   => $this->day(4),
            'status'              => ShiftSwapStatus::Pending,
        ]);
        $this->waitsFor($swap, $this->approver());

        return $swap;
    }

    protected function leaveOf(Employee $employee, string $from, string $to, LeaveStatus $status, array $with = []): LeaveRequest
    {
        $type = LeaveType::query()->where('for_requests', true)->orderBy('id')->first();

        return LeaveRequest::create([
            'employee_id'     => $employee->id,
            'leave_type_id'   => $type->id,
            'origin'          => LeaveOrigin::Request,
            'deducts_balance' => true,
            'start_date'      => $from,
            'end_date'        => $to,
            'requested_days'  => 2,
            'status'          => $status,
            ...$with,
        ]);
    }

    /** Sends a subject to this person, as its first and only step or before another's. */
    protected function waitsFor(Approvable&Model $subject, Employee ...$approvers): Approval
    {
        return app(ApprovalService::class)->submit($subject, ApprovalRoute::sequential(
            RejectionPolicy::Ends,
            ...array_map(static fn (Employee $approver): StepDefinition => StepDefinition::namedEmployee($approver->id), $approvers),
        ));
    }

    private ?Employee $approver = null;

    protected function approver(): Employee
    {
        return $this->approver ??= $this->leaver();
    }
}
