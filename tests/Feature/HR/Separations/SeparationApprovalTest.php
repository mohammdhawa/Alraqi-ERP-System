<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Enums\SkipReason;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** المدير العام decides (end-of-service design §4.2, §4.3). */
class SeparationApprovalTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function send(Employee $employee, array $with = []): TestResponse
    {
        return $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(30), ...$with]);
    }

    private function decide(string $what, array $with = []): TestResponse
    {
        $step = ApprovalStep::query()->latest('id')->first();

        return $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/{$what}", $with);
    }

    private function cancel(EmployeeSeparation $record, ?string $reason = 'عاد عن قراره'): TestResponse
    {
        return $this->postJson("/api/hr/separations/{$record->id}/cancel", ['reason' => $reason]);
    }

    public function test_approving_writes_the_last_day_and_nothing_else(): void
    {
        $gm = $this->gm();
        $employee = $this->leaver();
        $this->hr();
        $this->send($employee)->assertCreated();

        Sanctum::actingAs($gm);
        $this->getJson('/api/me/approvals')->assertOk()
            ->assertJsonPath('data.0.subject.title', "إنهاء خدمة: {$employee->full_name}")
            ->assertJsonPath('data.0.subject.summary', "استقالة · آخر يوم {$this->day(30)}");
        $this->decide('approve')->assertOk();

        $record = EmployeeSeparation::sole();
        $this->assertSame(SeparationStatus::Approved, $record->status);
        $this->assertNotNull($record->approved_at);
        $this->assertSame($this->day(30), $employee->fresh()->termination_date->toDateString());
        $this->assertSame(EmployeeStatus::Active, $employee->fresh()->status);
        $this->assertTrue($employee->user->fresh()->is_active);
    }

    public function test_a_refusal_leaves_the_employee(): void
    {
        $gm = $this->gm();
        $employee = $this->leaver();
        $before = $employee->fresh()->getAttributes();
        $this->hr();
        $this->send($employee)->assertCreated();

        Sanctum::actingAs($gm);
        $this->decide('reject')->assertUnprocessable()->assertJsonValidationErrors(['note' => 'اكتب سبب الرفض.']);
        $this->decide('reject', ['note' => '  '])->assertUnprocessable();
        $this->assertSame(SeparationStatus::Pending, EmployeeSeparation::sole()->status);

        $this->decide('reject', ['note' => 'يبقى حتى نهاية المشروع'])->assertOk();
        $this->assertSame(SeparationStatus::Rejected, EmployeeSeparation::sole()->status);
        $this->assertSame($before, $employee->fresh()->getAttributes());
    }

    public function test_a_death_or_a_transfer_needs_none(): void
    {
        $this->hr();   // and nobody holds the top post

        foreach ([['reason' => 6], ['reason' => 4, 'company' => 'أصل']] as $with) {
            $employee = $this->leaver();
            $this->send($employee, $with)->assertCreated()->assertJsonPath('data.state.value', 2);
            $this->assertSame($this->day(30), $employee->fresh()->termination_date->toDateString());
        }
        $this->assertSame(0, Approval::query()->count());
    }

    public function test_the_general_manager_records_it(): void
    {
        $gm = $this->gm();
        $this->hr(employee: $gm->employee);

        $this->send($this->leaver())->assertCreated()->assertJsonPath('data.state.value', 2);
        $this->assertSame(0, Approval::query()->count());
    }

    public function test_nobody_to_approve(): void
    {
        $this->hr();
        $this->send($this->leaver())->assertUnprocessable();

        $gm = $this->gm();
        $gm->update(['is_active' => false]);
        $this->send($this->leaver())->assertUnprocessable();
        $this->assertSame(0, EmployeeSeparation::query()->count());
    }

    public function test_the_step_stays_with_the_general_manager(): void
    {
        $gm = $this->gm();
        $this->hr();
        $this->send($this->leaver())->assertCreated();
        $step = ApprovalStep::sole();
        $other = $this->leaver();
        $url = "/api/approvals/{$step->approval_id}/steps/{$step->id}/assignee";
        $sent = ['employee_id' => $other->id, 'reason' => 'مسافر هذا الأسبوع'];

        Sanctum::actingAs($gm);
        $this->getJson("/api/approvals/{$step->approval_id}")->assertOk()->assertJsonPath('data.can_reassign', false);

        $this->actingAsScopedUser(['approvals.view', 'approvals.reassign'], ScopeType::Company, null, $this->needless()->id);
        $this->patchJson($url, $sent)->assertForbidden();
        $this->getJson('/api/approvals')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/approvals/{$step->approval_id}")->assertForbidden();

        $this->actingAsAdmin();
        $this->getJson("/api/approvals/{$step->approval_id}")->assertOk()->assertJsonPath('data.can_reassign', false);
        $this->patchJson($url, $sent)->assertUnprocessable()->assertJsonPath('message', 'قرار إنهاء الخدمة للمدير العام وحده.');
        $this->assertSame($gm->employee_id, $step->fresh()->approver_id);
    }

    public function test_the_post_changes_hands(): void
    {
        $old = $this->gm();
        $hr = $this->hr();
        $employee = $this->leaver();
        $this->send($employee)->assertCreated();

        $new = $this->leaver();
        Department::query()->where('level', 1)->sole()->update(['manager_id' => $new->id]);

        Sanctum::actingAs($old);
        $this->decide('approve')->assertUnprocessable()
            ->assertJsonPath('message', 'تغيّر المدير العام. يُسحب هذا الطلب ويُسجَّل من جديد.');
        $this->assertNull($employee->fresh()->termination_date);

        Sanctum::actingAs($hr);
        $this->cancel(EmployeeSeparation::sole())->assertOk();
        $this->send($employee)->assertCreated();
        $this->assertSame($new->id, ApprovalStep::query()->latest('id')->first()->approver_id);
    }

    public function test_whoever_recorded_it_withdraws(): void
    {
        $this->gm();
        $hr = $this->hr();
        $this->send($this->leaver())->assertCreated();

        $this->postJson('/api/approvals/'.Approval::sole()->id.'/withdraw')->assertOk();

        $record = EmployeeSeparation::sole();
        $this->assertSame([SeparationStatus::Cancelled, $hr->id, null], [$record->status, $record->cancelled_by, $record->cancel_reason]);
    }

    public function test_another_holder_cancels_one_that_waits(): void
    {
        $this->gm();
        $this->hr();
        $this->send($this->leaver())->assertCreated();
        $other = $this->hr();
        $record = EmployeeSeparation::sole();

        $this->cancel($record, null)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->cancel($record)->assertOk()->assertJsonPath('message', 'أُلغي إنهاء الخدمة.');

        $record->refresh();
        $this->assertSame([SeparationStatus::Cancelled, $other->id, 'عاد عن قراره'], [$record->status, $record->cancelled_by, $record->cancel_reason]);
        $this->assertSame(ApprovalStatus::Cancelled, Approval::sole()->status);
        $this->assertSame(SkipReason::ClosedByCancellation, ApprovalStep::sole()->skip_reason);
    }

    public function test_an_approved_one_is_cancelled(): void
    {
        $employee = $this->leaver();
        $record = $this->separationOf($employee, $this->day(10));
        $this->hr();

        $this->cancel($record)->assertOk();
        $this->assertSame(SeparationStatus::Cancelled, $record->fresh()->status);
        $this->assertNull($employee->fresh()->termination_date);

        foreach ([SeparationStatus::Closed, SeparationStatus::Rejected, SeparationStatus::Cancelled] as $status) {
            $record->update(['status' => $status]);
            $this->cancel($record)->assertConflict();
        }
    }

    public function test_who_may_cancel(): void
    {
        $employee = $this->leaver();
        $record = $this->separationOf($employee, $this->day(10));

        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->cancel($record)->assertForbidden();
        $this->hr([], ScopeType::Unit, $this->leaver()->department_id);
        $this->cancel($record)->assertForbidden();
        $this->hr(employee: $employee);
        $this->cancel($record)->assertNotFound();
        $this->assertSame(SeparationStatus::Approved, $record->fresh()->status);
    }

    public function test_a_cancelled_request_cannot_be_approved(): void
    {
        $gm = $this->gm();
        $employee = $this->leaver();
        $this->hr();
        $this->send($employee)->assertCreated();
        $this->cancel(EmployeeSeparation::sole())->assertOk();

        Sanctum::actingAs($gm);
        $this->decide('approve')->assertUnprocessable();
        $this->assertSame(SeparationStatus::Cancelled, EmployeeSeparation::sole()->status);
        $this->assertNull($employee->fresh()->termination_date);
    }

    /** The log of the employee's own row would otherwise say it to one who works in HR. */
    public function test_the_last_day_is_not_in_the_employees_trail(): void
    {
        $this->hr();
        $employee = $this->leaver();
        $rows = DB::table('audit_logs')->where('auditable_type', 'employee')->where('auditable_id', $employee->id)->count();

        $this->send($employee, ['reason' => 6])->assertCreated();

        $this->assertSame($rows, DB::table('audit_logs')->where('auditable_type', 'employee')->where('auditable_id', $employee->id)->count());
    }

    private function needless(): Employee
    {
        return Employee::factory()->create();
    }
}
