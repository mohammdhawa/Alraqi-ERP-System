<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Departments\Exceptions\ManagerIsLeavingException;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The unit someone who leaves manages (end-of-service design §5). */
class UnitSuccessionTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private Employee $head;

    private Department $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gm();
        $this->hr();
        $this->unit = $this->unit('إدارة المشاريع');
        $this->head = $this->leaver(['department_id' => $this->unit->id]);
        $this->unit->update(['manager_id' => $this->head->id]);
    }

    private function send(Employee $employee, array $with = []): TestResponse
    {
        return $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(30), ...$with]);
    }

    public function test_a_managers_unit_is_asked(): void
    {
        $next = $this->leaver();

        $this->send($this->head)->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        $this->send($this->head, ['leave_vacant' => false])->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        $this->send($this->head, ['next_manager_id' => $next->id, 'leave_vacant' => true])->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');

        $this->send($this->head, ['next_manager_id' => $next->id])->assertCreated();
        $record = EmployeeSeparation::sole();
        $this->assertSame([$this->unit->id, $next->id, false], [$record->department_id, $record->next_manager_id, $record->leave_vacant]);
        $this->assertSame($this->head->id, (int) $this->unit->fresh()->manager_id);
    }

    public function test_it_may_be_left_empty(): void
    {
        $this->send($this->head, ['leave_vacant' => true])->assertCreated();

        $record = EmployeeSeparation::sole();
        $this->assertSame([$this->unit->id, null, true], [$record->department_id, $record->next_manager_id, $record->leave_vacant]);
        $this->assertSame($this->head->id, (int) $this->unit->fresh()->manager_id);
    }

    public function test_someone_who_manages_nothing_is_asked_nothing(): void
    {
        $employee = $this->leaver();

        $this->send($employee, ['next_manager_id' => $this->leaver()->id])->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        $this->send($employee, ['leave_vacant' => true])->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        $this->send($employee, ['leave_vacant' => false, 'next_manager_id' => null])->assertCreated();
        $this->assertNull(EmployeeSeparation::sole()->leave_vacant);
    }

    public function test_who_may_be_next(): void
    {
        $other = $this->leaver();
        $this->unit('إدارة أخرى')->update(['manager_id' => $other->id]);
        $leaving = $this->leaver();
        $this->separationOf($leaving, $this->day(9), ['status' => SeparationStatus::Pending]);

        foreach ([
            'suspended' => $this->leaver(['status' => EmployeeStatus::Suspended]),
            'gone'      => $this->leaver(['status' => EmployeeStatus::Terminated]),
            'a manager' => $other,
            'leaving'   => $leaving,
            'themself'  => $this->head,
        ] as $why => $next) {
            $response = $this->send($this->head, ['next_manager_id' => $next->id]);
            $this->assertSame(422, $response->status(), $why);
            $response->assertJsonValidationErrors('next_manager_id');
        }

        $stayed = $this->leaver();
        $this->separationOf($stayed, $this->day(9), ['status' => SeparationStatus::Rejected]);
        $this->separationOf($stayed, $this->day(9), ['status' => SeparationStatus::Cancelled]);
        $this->send($this->head, ['next_manager_id' => $stayed->id])->assertCreated();
    }

    /** Whoever edits units need not know that someone is leaving, so no reason is given. */
    public function test_a_leaver_cannot_be_made_a_manager(): void
    {
        $this->separationOf($this->head, $this->day(9));
        $leaving = $this->leaver();
        $this->separationOf($leaving, $this->day(9), ['status' => SeparationStatus::Pending]);
        $other = $this->unit('إدارة أخرى');
        $this->actingAsAdmin();

        $this->patchJson("/api/departments/{$other->id}", ['manager_id' => $leaving->id])->assertUnprocessable()
            ->assertJsonPath('message', 'لا يمكن تعيين هذا الموظف مديراً لوحدة الآن. راجع الموارد البشرية.');
        $this->patchJson("/api/departments/{$this->unit->id}", ['name' => 'المشاريع'])->assertOk();
        $this->assertSame('المشاريع', $this->unit->fresh()->name);
    }

    public function test_a_restored_unit_does_not_bring_a_leaver_back(): void
    {
        $other = $this->unit('إدارة أخرى');
        $leaving = $this->leaver();
        $other->update(['manager_id' => $leaving->id]);
        $other->delete();
        $this->separationOf($leaving, $this->day(9));

        $this->expectException(ManagerIsLeavingException::class);
        $other->restore();
    }

    public function test_someone_who_has_left_is_given_no_unit(): void
    {
        $gone = $this->leaver();
        $deleted = $this->unit('وحدة محذوفة');
        $deleted->update(['manager_id' => $gone->id]);
        $deleted->delete();
        $this->separationOf($gone, $this->day(-1));
        $this->artisan('hr:separations-close');
        $this->actingAsAdmin();

        $this->patchJson("/api/departments/{$this->unit('إدارة أخرى')->id}", ['manager_id' => $gone->id])->assertUnprocessable()
            ->assertJsonPath('message', 'انتهت خدمة هذا الموظف، فلا يُعيَّن مديراً لوحدة.');

        $deleted->refresh()->restore();
        $this->assertNull($deleted->fresh()->manager_id);
    }

    /** A refusal used for nothing else would tell them: it is accepted, and closing leaves the post empty. */
    public function test_naming_oneself_is_not_refused_for_leaving(): void
    {
        $me = $this->hr();
        $this->separationOf($me->employee, $this->day(9));

        $this->postJson("/api/hr/employees/{$this->head->id}/separations", ['reason' => 6, 'last_day' => $this->day(20), 'next_manager_id' => $me->employee_id])->assertCreated();

        $admin = $this->actingAsAdmin();
        $self = $this->leaver();
        $self->user()->forceDelete();
        $admin->forceFill(['employee_id' => $self->id])->save();
        $this->separationOf($self, $this->day(-1));
        $other = $this->unit('إدارة أخرى');
        $this->patchJson("/api/departments/{$other->id}", ['manager_id' => $self->id])->assertOk();

        $hr = $this->hr();
        $this->artisan('hr:separations-close');
        $this->assertNull($other->fresh()->manager_id);
        $this->assertStringEndsWith('وحدته بلا مدير.', $this->told($hr)[0][1]);
    }
}
