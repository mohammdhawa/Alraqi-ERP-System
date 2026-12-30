<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** The records of leaving, their scopes and their permission (end-of-service design §9, §12). */
class SeparationTablesTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    public function test_a_record_as_it_is_kept(): void
    {
        $employee = $this->leaver();
        $record = $this->separationOf($employee, $this->day(30), ['handover' => ['tasks' => ['count' => 2]]])->fresh();

        $this->assertSame([SeparationReason::Resignation, SeparationStatus::Approved, $this->day(30)],
            [$record->reason, $record->status, $record->last_day->toDateString()]);
        $this->assertSame(2, $record->handover['tasks']['count']);
        $this->assertTrue($employee->openSeparation->is($record));
    }

    public function test_who_left_without_a_record(): void
    {
        $old = $this->leaver(['status' => EmployeeStatus::Terminated]);
        $done = $this->leaver(['status' => EmployeeStatus::Terminated]);
        $this->separationOf($done, $this->day(-30), ['status' => SeparationStatus::Closed]);
        $refused = $this->leaver(['status' => EmployeeStatus::Terminated]);
        $this->separationOf($refused, $this->day(-30), ['status' => SeparationStatus::Rejected]);
        $this->leaver();

        $this->assertSame([$old->id, $refused->id], Employee::query()->unrecorded()->orderBy('id')->pluck('id')->all());
    }

    public function test_who_is_leaving(): void
    {
        $leaving = $this->leaver();
        $this->separationOf($leaving, $this->day(5));
        $waiting = $this->leaver();
        $this->separationOf($waiting, $this->day(5), ['status' => SeparationStatus::Pending]);

        $ids = Employee::query()->notLeaving()->pluck('id');
        $this->assertFalse($ids->contains($leaving->id));
        $this->assertTrue($ids->contains($waiting->id));
    }

    public function test_an_open_record_blocks_deleting(): void
    {
        $employee = $this->leaver();
        $record = $this->separationOf($employee, $this->day(10));
        $this->actingAsAdmin();

        $this->deleteJson("/api/hr/employees/{$employee->id}")->assertConflict()
            ->assertJsonPath('message', 'أُلغِ إنهاء خدمته أولاً، ثم احذف السجل.');
        $this->assertNotSoftDeleted($employee);

        $record->update(['status' => SeparationStatus::Cancelled]);
        $this->deleteJson("/api/hr/employees/{$employee->id}")->assertOk();
    }

    public function test_the_permission_is_held_over_units(): void
    {
        $here = $this->leaver();
        $elsewhere = $this->leaver();
        $user = $this->hr([], ScopeType::Unit, $here->department_id);

        $this->assertTrue(Gate::forUser($user)->allows('manageSeparations', $here));
        $this->assertFalse(Gate::forUser($user)->allows('manageSeparations', $elsewhere));
    }
}
