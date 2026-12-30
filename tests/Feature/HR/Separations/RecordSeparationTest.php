<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Exceptions\SeparationException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** HR records that someone is leaving (end-of-service design §4.1, §9). */
class RecordSeparationTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function send(Employee $employee, array $with = []): TestResponse
    {
        return $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(30), ...$with]);
    }

    public function test_a_record_changes_nothing_yet(): void
    {
        $this->gm();
        $employee = $this->leaver();
        $before = $employee->fresh()->getAttributes();
        $hr = $this->hr();

        $this->send($employee, ['note' => 'استقال كتابةً'])
            ->assertCreated()
            ->assertJsonPath('message', 'سُجّل إنهاء الخدمة.')
            ->assertJsonPath('data.state.value', 1);

        $record = EmployeeSeparation::sole();
        $this->assertSame([$hr->id, 'استقال كتابةً', $this->day(30)], [$record->recorded_by, $record->note, $record->last_day->toDateString()]);
        $this->assertSame($before, $employee->fresh()->getAttributes());
        $this->assertTrue($employee->user->fresh()->is_active);
    }

    public function test_what_each_reason_asks(): void
    {
        $this->gm();
        $this->hr();
        $employee = $this->leaver();

        $this->send($employee, ['reason' => 4])->assertUnprocessable()->assertJsonValidationErrors('company');
        $this->send($employee, ['reason' => 7])->assertUnprocessable()->assertJsonValidationErrors('explanation');
        $this->send($employee, ['reason' => 8])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->send($employee, ['company' => 'أصل', 'explanation' => 'لا شيء'])->assertCreated();

        $record = EmployeeSeparation::sole();
        $this->assertSame([null, null], [$record->company, $record->explanation]);
    }

    public function test_the_last_day(): void
    {
        $this->gm();
        $this->hr();

        $this->send($this->leaver(), ['last_day' => '2019-12-31'])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->send($this->leaver(), ['last_day' => '31/12/2026'])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        foreach (['2020-01-01', $this->day(-365), $this->day(), $this->day(365)] as $day) {
            $this->send($this->leaver(), ['last_day' => $day])->assertCreated();
        }
        $this->send($this->leaver(['hire_date' => null]), ['last_day' => '2001-01-01'])->assertCreated();
    }

    public function test_a_second_is_refused(): void
    {
        $this->gm();
        $this->hr();
        $employee = $this->leaver();
        $this->send($employee)->assertCreated();
        $record = EmployeeSeparation::sole();

        $this->send($employee)->assertConflict();
        $record->update(['status' => SeparationStatus::Approved]);
        $this->send($employee)->assertConflict();
        $record->update(['status' => SeparationStatus::Rejected]);
        $this->send($employee)->assertCreated();
        EmployeeSeparation::query()->latest('id')->first()->update(['status' => SeparationStatus::Cancelled]);
        $this->send($employee)->assertCreated();
    }

    public function test_who_may_record(): void
    {
        $this->gm();
        $employee = $this->leaver();

        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->send($employee)->assertForbidden();

        $this->hr([], ScopeType::Unit, $this->leaver()->department_id);
        $this->send($employee)->assertForbidden();
        $this->hr([], ScopeType::Unit, $employee->department_id);
        $this->send($employee)->assertCreated();

        $this->actingAsAdmin();   // an account that is no employee's
        $this->send($this->leaver())->assertUnprocessable();
        $this->assertSame(1, EmployeeSeparation::query()->count());
    }

    /** The answer does not change with what is on record, or it would say so. */
    public function test_nobody_records_their_own(): void
    {
        $this->gm();
        $holder = $this->leaver();
        $this->hr(employee: $holder);

        $admin = $this->leaver();
        $adminUser = User::query()->where('employee_id', $admin->id)->sole();
        $adminUser->roles()->attach(Role::where('name', User::SUPER_ADMIN_ROLE)->value('id'));

        foreach ([null, $this->day(9)] as $open) {
            if ($open !== null) {
                $this->separationOf($holder, $open);
                $this->separationOf($admin, $open);
            }
            $this->send($holder)->assertForbidden()->assertJsonPath('message', SeparationException::OWN);
        }
        Sanctum::actingAs($adminUser);
        $this->send($admin)->assertForbidden()->assertJsonPath('message', SeparationException::OWN);
    }

    public function test_the_general_managers_own(): void
    {
        $gm = $this->gm();
        $this->hr();

        foreach ([1, 6] as $reason) {
            $this->send($gm->employee, ['reason' => $reason, 'leave_vacant' => true])->assertUnprocessable()
                ->assertJsonPath('message', 'عيّن المدير العام الجديد أولاً.');
        }
    }
}
