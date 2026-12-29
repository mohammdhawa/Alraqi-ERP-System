<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Attendance\Enums\AttendanceRecordStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Services\CyclePeople;
use App\Modules\Performance\Services\QuarterDays;
use App\Modules\Performance\Support\QuarterFigures;
use App\Modules\Scheduling\Models\OfficialHoliday;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Attendance\Concerns\FakesApprovedLeave;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** The share of the employee's own scheduled days they were there for (evaluation design §7.2, D1; plan F8). */
class QuarterDaysTest extends TestCase
{
    use FakesApprovedLeave;
    use PerformanceFixtures;
    use RefreshDatabase;

    private ?PerformanceCycle $q1 = null;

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

    private function figures(Employee $employee): QuarterFigures
    {
        $this->q1 ??= $this->cycle();
        $people = app(CyclePeople::class)->for($this->q1)->only($employee->id);

        return app(QuarterDays::class)->for($people, $this->q1->period())[$employee->id];
    }

    /** Leave covering exactly `$days` scheduled days from January 1st; `$works` says which dates are theirs. */
    private function leaveOver(Employee $employee, int $days, callable $works): void
    {
        $this->leaveSpans = [];
        for ($day = CarbonImmutable::parse('2027-01-01'); $days > 0; $day = $day->addDay()) {
            $days -= $works($day) ? 1 : 0;
        }
        $this->grantLeave($employee, '2027-01-01', $day->subDay()->toDateString());
    }

    public function test_office_staff_against_sixty_percent(): void
    {
        $staff = $this->people['staff'];
        $office = static fn (CarbonImmutable $day): bool => ! $day->isFriday();

        $full = $this->figures($staff);
        $this->assertSame([77, 0, 90, 90, 100.0], [$full->scheduled, $full->leave, $full->employedDays, $full->quarterDays, $full->share()]);

        $this->leaveOver($staff, 30, $office);
        $this->assertSame([30, 61.04, true], [$this->figures($staff)->leave, $this->figures($staff)->share(), $this->figures($staff)->meets(60)]);

        $this->leaveOver($staff, 31, $office);
        $this->assertSame([31, 59.74, false], [$this->figures($staff)->leave, $this->figures($staff)->share(), $this->figures($staff)->meets(60)]);
    }

    public function test_a_guard_is_measured_on_their_own_days(): void
    {
        $guard = $this->people['staff2'];
        $this->makeGuard($guard);
        $onDuty = static fn (CarbonImmutable $day): bool => ($day->dayOfYear - 1) % 6 < 3;

        $this->assertSame([45, 100.0], [$this->figures($guard)->scheduled, $this->figures($guard)->share()]);

        $this->leaveOver($guard, 18, $onDuty);
        $this->assertSame([18, 60.0, true], [$this->figures($guard)->leave, $this->figures($guard)->share(), $this->figures($guard)->meets(60)]);

        $this->leaveOver($guard, 19, $onDuty);
        $this->assertSame([57.78, false], [$this->figures($guard)->share(), $this->figures($guard)->meets(60)]);
    }

    public function test_an_excuse_subtracts_and_an_absence_does_not(): void
    {
        $staff = $this->people['staff'];
        $this->assertSame(0, $this->figures($staff)->leave);
        $this->assertSame(100.0, $this->figures($staff)->share());

        $this->grantLeave($staff, '2027-01-04', '2027-01-04', excuse: true);
        $this->assertSame(1, $this->figures($staff)->leave);
    }

    public function test_days_before_the_hire_date_are_not_read(): void
    {
        $unit = $this->units['a1'];
        $enough = $this->person($unit, ['hire_date' => '2027-02-06']);
        $short = $this->person($unit, ['hire_date' => '2027-02-07']);

        $figures = $this->figures($enough);
        // 54 days less their 7 Fridays.
        $this->assertSame([54, 47, 60.0, true], [$figures->employedDays, $figures->scheduled, $figures->share(), $figures->meets(60)]);
        $this->assertSame([58.89, false], [$this->figures($short)->share(), $this->figures($short)->meets(60)]);
    }

    public function test_a_holiday_is_not_scheduled(): void
    {
        OfficialHoliday::create(['name' => 'عطلة', 'starts_on' => '2027-01-02', 'ends_on' => '2027-01-03']);

        $figures = $this->figures($this->people['staff']);
        $this->assertSame([75, 100.0], [$figures->scheduled, $figures->share()]);
    }

    public function test_nothing_scheduled_meets_nothing(): void
    {
        $friday = $this->person($this->units['a1'], ['hire_date' => '2027-03-26', 'termination_date' => '2027-03-26']);

        $figures = $this->figures($friday);
        $this->assertSame([0, 0.0, false], [$figures->scheduled, $figures->share(), $figures->meets(1)]);
    }

    public function test_a_missing_checkout_counts_once_a_duty(): void
    {
        $guard = $this->people['staff2'];
        $this->makeGuard($guard);
        $record = AttendanceRecord::factory()->checkIn()->create([
            'employee_id' => $guard->id, 'recorded_at' => '2027-01-01 08:00:00', 'status' => AttendanceRecordStatus::MissingCheckout,
        ]);

        $this->assertSame(1, $this->figures($guard)->missingCheckouts);

        $this->actingAsAdmin();
        $this->patchJson("/api/attendance/records/{$record->id}/checkout", ['checked_out_at' => '2027-01-04 08:00:00', 'note' => 'نسي تسجيل الانصراف'])->assertSuccessful();
        $this->assertSame(0, $this->figures($guard)->missingCheckouts);
    }
}
