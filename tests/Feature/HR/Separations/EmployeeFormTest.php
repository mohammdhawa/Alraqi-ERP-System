<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\Gender;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The employee form ends nobody's service (end-of-service design §4.2, §12). */
class EmployeeFormTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private const FROM_THERE = 'يُسجَّل آخر يوم عمل من «إنهاء الخدمة».';

    private function save(Employee $employee, array $sent): TestResponse
    {
        return $this->putJson("/api/hr/employees/{$employee->id}", $sent);
    }

    private function stale(Employee $employee, ?string $day): void
    {
        DB::table('employees')->where('id', $employee->id)->update(['termination_date' => $day]);
    }

    private function lastDay(Employee $employee): ?string
    {
        return $employee->fresh()->termination_date?->toDateString();
    }

    public function test_the_status(): void
    {
        $this->actingAsAdmin();
        $employee = $this->leaver();

        $this->save($employee, ['status' => 3])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'تُنهى الخدمة من «إنهاء الخدمة».']);
        $this->save($employee, ['status' => 1])->assertOk();
        $this->save($employee, ['status' => 2])->assertOk();
        $this->save($employee, ['status' => 3])->assertUnprocessable();
        $this->save($employee, ['status' => 1])->assertOk();

        $gone = $this->leaver(['status' => EmployeeStatus::Terminated]);
        foreach ([1, 2] as $status) {
            $this->save($gone, ['status' => $status])->assertUnprocessable()
                ->assertJsonValidationErrors(['status' => 'يُعاد الموظف إلى العمل من «إعادة إلى العمل» في سجله.']);
        }
        $this->save($gone, ['status' => 3, 'phone' => '0999999999'])->assertOk();
        $this->assertSame(EmployeeStatus::Terminated, $gone->fresh()->status);
    }

    public function test_the_last_day(): void
    {
        $this->actingAsAdmin();
        $employee = $this->leaver();

        $this->save($employee, ['termination_date' => $this->day(9)])->assertUnprocessable()->assertJsonValidationErrors(['termination_date' => self::FROM_THERE]);
        $this->save($employee, ['termination_date' => null])->assertOk();

        // One the old form left on somebody who is still here.
        $this->stale($employee, $this->day(-9));
        $this->save($employee, ['termination_date' => $this->day(-9), 'phone' => '0999999999'])->assertOk();
        $this->save($employee, ['termination_date' => $this->day(-8)])->assertUnprocessable();
        $this->assertSame($this->day(-9), $this->lastDay($employee));
        $this->save($employee, ['termination_date' => null])->assertOk();
        $this->assertNull($this->lastDay($employee));

        $this->separationOf($employee, $this->day(9));
        $this->save($employee, ['termination_date' => null])->assertUnprocessable()->assertJsonValidationErrors(['termination_date' => self::FROM_THERE]);
        $this->save($employee, ['termination_date' => $this->day(9)])->assertOk();
        $this->assertSame($this->day(9), $this->lastDay($employee));

        $gone = $this->leaver(['status' => EmployeeStatus::Terminated, 'termination_date' => $this->day(-9)]);
        $this->save($gone, ['termination_date' => null])->assertUnprocessable();
    }

    public function test_adding_someone(): void
    {
        $this->actingAsAdmin();
        $new = ['employee_number' => '58297464', 'first_name' => 'أحمد', 'middle_name' => 'علي', 'last_name' => 'سعيد', 'gender' => Gender::Male->value];

        $this->postJson('/api/hr/employees', [...$new, 'termination_date' => $this->day(9)])
            ->assertUnprocessable()->assertJsonValidationErrors(['termination_date' => self::FROM_THERE]);

        $this->postJson('/api/hr/employees', [...$new, 'termination_date' => null, 'status' => 3])->assertCreated();
        $employee = Employee::query()->where('employee_number', '58297464')->sole();
        $this->assertSame(EmployeeStatus::Terminated, $employee->status);
        $this->assertFalse($employee->user->is_active);
    }

    /** Whatever they send, they learn nothing: the same answers with a last day approved and without. */
    public function test_ones_own_record(): void
    {
        $employee = $this->leaver();
        $this->actingAsScopedUser(['hr.employees.view', 'hr.employees.update'], ScopeType::Company, null, $this->alone($employee));

        foreach ([false, true] as $leaving) {
            if ($leaving) {
                $this->separationOf($employee, $this->day(9));
            }
            $this->save($employee, ['termination_date' => null])->assertOk();
            foreach ([9, 8] as $day) {
                $this->save($employee, ['termination_date' => $this->day($day)])->assertUnprocessable()
                    ->assertJsonValidationErrors(['termination_date' => self::FROM_THERE]);
            }
        }
        $this->assertSame($this->day(9), $this->lastDay($employee));
        $this->assertSame(SeparationStatus::Approved, $employee->separations()->sole()->status);
    }

    private function alone(Employee $employee): int
    {
        $employee->user()->forceDelete();

        return $employee->id;
    }
}
