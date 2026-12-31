<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Models\Approval;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Someone who left with no reason on record (end-of-service design §11). */
class UnrecordedTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function gone(array $with = []): Employee
    {
        return $this->leaver(['status' => EmployeeStatus::Terminated, ...$with]);
    }

    private function complete(Employee $employee, array $with = []): TestResponse
    {
        return $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(-90), ...$with]);
    }

    private function waiting(): int
    {
        return $this->getJson('/api/hr/separations')->json('counts.unrecorded');
    }

    public function test_completing_one_with_no_record(): void
    {
        $this->gm();
        $employee = $this->gone();
        $employee->user->update(['is_active' => true]);   // an administrator's decision, not this one's
        $this->hr();
        $this->assertSame(1, $this->waiting());
        $this->getJson("/api/hr/employees/{$employee->id}/separations")->assertJsonPath('data.completes', true);

        $this->complete($employee)->assertCreated()->assertJsonPath('data.state.value', 3)->assertJsonPath('message', 'سُجّل سبب انتهاء الخدمة.');

        $record = EmployeeSeparation::sole();
        $this->assertSame([SeparationStatus::Closed, null, null, '2020-01-01'], [$record->status, $record->approved_at, $record->handover, $record->starts_on->toDateString()]);
        $this->assertNotNull($record->closed_at);
        $this->assertSame($this->day(-90), $employee->fresh()->termination_date->toDateString());
        $this->assertSame($this->day(-90), $employee->assignments()->sole()->to_date->toDateString());
        $this->assertSame([EmployeeStatus::Terminated, true], [$employee->fresh()->status, $employee->user->fresh()->is_active]);
        $this->assertSame([0, 0, 0], [$this->waiting(), Approval::query()->count(), DB::table('notifications')->count()]);
        $this->getJson("/api/hr/employees/{$employee->id}/separations")->assertJsonPath('data.completes', false);

        $this->complete($employee)->assertConflict()->assertJsonPath('message', 'انتهت خدمة هذا الموظف.');
    }

    public function test_the_last_day_is_in_the_past(): void
    {
        $this->hr();
        $employee = $this->gone();

        $this->complete($employee, ['last_day' => $this->day(1)])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->complete($employee, ['last_day' => '2019-12-31'])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->complete($employee, ['last_day' => $this->day()])->assertCreated();
    }

    public function test_completing_a_manager_who_has_gone(): void
    {
        $unit = $this->unit('إدارة المشاريع');
        $employee = $this->gone(['department_id' => $unit->id]);
        DB::table('departments')->where('id', $unit->id)->update(['manager_id' => $employee->id]);   // from before the rule
        $next = $this->leaver();
        $this->hr();

        $this->complete($employee)->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        $this->complete($employee, ['next_manager_id' => $next->id])->assertCreated();

        $this->assertSame($next->id, (int) $unit->fresh()->manager_id);
        $this->assertSame([['unit.manager_assigned', 'وحدة إدارة المشاريع.']], $this->told($next->user));
    }

    public function test_the_top_unit_is_not_handed_over_here(): void
    {
        $gm = $this->gm();
        DB::table('employees')->where('id', $gm->employee_id)->update(['status' => EmployeeStatus::Terminated->value]);
        $this->hr();

        $this->complete($gm->employee->refresh(), ['leave_vacant' => true])->assertUnprocessable();
        $this->assertSame(0, EmployeeSeparation::query()->count());
    }

    public function test_nobody_completes_their_own(): void
    {
        $employee = $this->gone();
        $this->hr(employee: $employee);

        $this->complete($employee)->assertForbidden();
    }
}
