<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Attendance\Enums\AttendanceRecordStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceDays;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\WarningCriterion;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeWarning;
use App\Modules\HR\Models\WarningType;
use App\Modules\Performance\Services\QuarterDays;
use App\Modules\Performance\Support\Quarter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** What HR settles before starting a cycle; none of it blocks (evaluation design §7). */
class CycleReadinessTest extends TestCase
{
    use PerformanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function readiness(int $cycle): TestResponse
    {
        $this->actingAsUserWithPermissions(['performance.cycles.manage']);

        return $this->getJson("/api/performance/cycles/{$cycle}/readiness")->assertOk();
    }

    private function missCheckout(Employee $employee, string $date): void
    {
        AttendanceRecord::factory()->checkIn()->create([
            'employee_id' => $employee->id, 'recorded_at' => "{$date} 08:00:00", 'status' => AttendanceRecordStatus::MissingCheckout,
        ]);
    }

    private function warn(Employee $employee, string $on, ?int $type = null): void
    {
        EmployeeWarning::create(['employee_id' => $employee->id, 'type' => 'إنذار', 'issued_on' => $on, 'warning_type_id' => $type]);
    }

    public function test_readiness_lists_what_to_settle(): void
    {
        ['staff' => $staff, 'staff2' => $staff2, 'headB' => $headB] = $this->people;
        $this->missCheckout($staff, '2027-02-01');
        $this->missCheckout($staff, '2027-02-02');
        $this->missCheckout($headB, '2027-02-01');
        $this->warn($staff2, '2027-03-31');
        $this->warn($staff2, '2026-12-31');
        $this->warn($staff, '2027-02-01', WarningType::create(['name' => 'س', 'criterion' => WarningCriterion::Conduct])->id);
        $unplaced = $this->person(null);
        $member = $this->person($this->units['bod']);
        $undated = $this->person($this->units['a1'], ['status' => EmployeeStatus::Terminated]);
        // Back at work with their old last day still recorded: in no cycle, so HR must see them.
        $returned = $this->person($this->units['a1'], ['termination_date' => '2026-11-01']);
        $this->person($this->units['a1'], ['termination_date' => '2027-12-31']);

        $this->readiness($this->cycle()->id)
            ->assertJsonPath('data.over', true)
            // All ten but gm, with the two added and the one leaving later;
            // not the undated nor the returned one.
            ->assertJsonPath('data.people', 12)
            ->assertJsonPath('data.settle.missing_checkouts', [
                ['employee' => ['id' => $staff->id, 'full_name' => $staff->full_name, 'employee_number' => $staff->employee_number], 'count' => 2],
                ['employee' => ['id' => $headB->id, 'full_name' => $headB->full_name, 'employee_number' => $headB->employee_number], 'count' => 1],
            ])
            ->assertJsonCount(1, 'data.settle.unclassified_warnings')
            ->assertJsonPath('data.settle.unclassified_warnings.0.employee.id', $staff2->id)
            ->assertJsonPath('data.settle.unclassified_warnings.0.count', 1)
            ->assertJsonCount(1, 'data.settle.without_manager')
            ->assertJsonPath('data.settle.without_manager.0.id', $unplaced->id)
            ->assertJsonCount(1, 'data.settle.under_the_board')
            ->assertJsonPath('data.settle.under_the_board.0.id', $member->id)
            ->assertJsonCount(1, 'data.settle.undated_departures')
            ->assertJsonPath('data.settle.undated_departures.0.id', $undated->id)
            ->assertJsonCount(1, 'data.settle.departed_but_active')
            ->assertJsonPath('data.settle.departed_but_active.0.id', $returned->id);
    }

    public function test_a_chosen_units_cycle_lists_its_own_people(): void
    {
        $this->missCheckout($this->people['staff'], '2027-02-01');
        $this->missCheckout($this->people['headB'], '2027-02-01');
        $this->warn($this->people['headB'], '2027-02-01');

        $this->readiness($this->cycle([$this->units['a']])->id)
            ->assertJsonPath('data.people', 4)
            ->assertJsonCount(1, 'data.settle.missing_checkouts')
            ->assertJsonPath('data.settle.missing_checkouts.0.employee.id', $this->people['staff']->id)
            ->assertJsonPath('data.settle.unclassified_warnings', []);
    }

    public function test_readiness_says_whether_the_quarter_is_over_and_who_is_missing(): void
    {
        $cycle = $this->cycle()->id;

        $this->today('2027-03-31');
        $this->readiness($cycle)->assertJsonPath('data.over', false)
            ->assertJsonPath('data.vacant', ['general_manager' => false, 'hr_manager' => false]);

        $this->today('2027-04-01');
        $this->units['ga']->update(['manager_id' => null]);
        $this->units['hr']->update(['manager_id' => null]);
        $this->readiness($cycle)->assertJsonPath('data.over', true)
            ->assertJsonPath('data.vacant', ['general_manager' => true, 'hr_manager' => true]);
    }

    /** Reading a quarter of days is the costly part: only those with a missing check-out are read. */
    public function test_only_people_with_a_missing_checkout_have_their_days_read(): void
    {
        $this->missCheckout($this->people['staff'], '2027-02-01');
        $cycle = $this->cycle();

        $read = [];
        $this->app->instance(QuarterDays::class, new class($read, app(AttendanceDays::class)) extends QuarterDays
        {
            /** @param  array<int, int>  $read */
            public function __construct(private array &$read, AttendanceDays $days)
            {
                parent::__construct($days);
            }

            public function for(Collection $people, Quarter $quarter): array
            {
                array_push($this->read, ...$people->keys()->all());

                return parent::for($people, $quarter);
            }
        });

        $this->readiness($cycle->id)->assertJsonCount(1, 'data.settle.missing_checkouts');
        $this->assertSame([$this->people['staff']->id], $read);
    }

    public function test_readiness_needs_the_permission(): void
    {
        $cycle = $this->cycle()->id;
        $this->actingAsUserWithPermissions(['performance.templates.manage']);

        $this->getJson("/api/performance/cycles/{$cycle}/readiness")->assertForbidden();
    }
}
