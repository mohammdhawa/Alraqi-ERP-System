<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\LastDuty;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Models\Shift;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** When someone's last day is over (end-of-service design §6). 2027-01-31 is a Sunday. */
class LastDutyTest extends TestCase
{
    use RefreshDatabase;

    private const LAST = '2027-01-31';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-01 06:00:00');
        $this->seed(SchedulingSeeder::class);
        $night = Shift::create(['code' => 'NIGHT', 'name' => 'ليلية', 'starts_at' => '22:00', 'duration_minutes' => 480]);
        WorkSchedule::createWithDays(['code' => 'NIGHTS', 'name' => 'ليلي', 'kind' => 1, 'cycle_days' => 7], array_fill(0, 7, $night->id));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function person(string $schedule, ?string $cycleStart = null): Employee
    {
        $employee = Employee::factory()->create();
        app(ScheduleAssigner::class)->assign($employee, WorkSchedule::where('code', $schedule)->sole(), '2027-01-01', $cycleStart, User::factory()->create());

        return $employee;
    }

    private function over(Employee $employee, string $at, string $lastDay = self::LAST): bool
    {
        return app(LastDuty::class)->isOver($employee, $lastDay, Carbon::parse($at, config('attendance.timezone')));
    }

    private function in(Employee $employee, string $at, string $shiftDate): void
    {
        AttendanceRecord::factory()->checkIn()->create(['employee_id' => $employee->id, 'recorded_at' => $at, 'shift_date' => $shiftDate]);
    }

    private function out(Employee $employee, string $at, string $shiftDate, array $with = []): void
    {
        AttendanceRecord::factory()->checkOut()->create(['employee_id' => $employee->id, 'recorded_at' => $at, 'shift_date' => $shiftDate, ...$with]);
    }

    public function test_an_ordinary_day(): void
    {
        $office = $this->person('OFFICE');
        $this->in($office, '2027-01-31 09:00:00', self::LAST);   // and no check-out

        foreach ([$office, Employee::factory()->create()] as $employee) {
            $this->assertFalse($this->over($employee, '2027-01-31 23:59:59'));
            $this->assertTrue($this->over($employee, '2027-02-01 00:00:00'));
        }
    }

    public function test_a_night_shift(): void
    {
        $employee = $this->person('NIGHTS');
        $this->in($employee, '2027-01-31 22:00:00', self::LAST);

        $this->assertFalse($this->over($employee, '2027-02-01 00:00:00'));
        $this->assertFalse($this->over($employee, '2027-02-01 05:00:00'));
        $this->assertFalse($this->over($employee, '2027-02-01 09:59:00'));
        $this->assertTrue($this->over($employee, '2027-02-01 10:00:00'));   // never checked out

        $this->out($employee, '2027-02-01 06:05:00', self::LAST, ['rejected_at' => now()]);
        $this->assertFalse($this->over($employee, '2027-02-01 07:00:00'), 'one HR refused never happened');
        $this->out($employee, '2027-02-01 06:05:00', self::LAST);
        $this->assertTrue($this->over($employee, '2027-02-01 07:00:00'));
    }

    public function test_not_yet_checked_in_at_midnight(): void
    {
        $employee = $this->person('NIGHTS');

        $this->assertFalse($this->over($employee, '2027-02-01 00:00:00'));
        $this->assertTrue($this->over($employee, '2027-02-01 10:00:00'));
    }

    public function test_the_night_before(): void
    {
        $employee = $this->person('NIGHTS');
        $nothing = WorkSchedule::createWithDays(['code' => 'NONE', 'name' => 'لا دوام', 'kind' => 1, 'cycle_days' => 7], array_fill(0, 7, null));
        app(ScheduleAssigner::class)->assign($employee, $nothing, self::LAST, null, User::factory()->create());
        $this->in($employee, '2027-01-30 22:00:00', '2027-01-30');

        $this->assertTrue($this->over($employee, '2027-02-01 00:00:00'));
    }

    /** The guards' watch: three days on, from 08:00 to 08:00. */
    public function test_a_guard_in_the_middle_of_a_watch(): void
    {
        $guard = $this->person('GUARD', '2027-01-30');   // 30, 31 and 1, one check-in
        $this->in($guard, '2027-01-30 08:00:00', '2027-01-30');

        $this->assertFalse($this->over($guard, '2027-02-01 07:00:00'));
        $this->assertTrue($this->over($guard, '2027-02-01 12:00:00'), 'four hours after the last day\'s shift, not the whole watch');

        $this->out($guard, '2027-02-01 08:00:00', '2027-01-30');
        $this->assertTrue($this->over($guard, '2027-02-01 08:30:00'));
    }

    public function test_long_past(): void
    {
        $this->assertTrue($this->over($this->person('NIGHTS'), '2027-04-01 00:00:00'));
    }
}
