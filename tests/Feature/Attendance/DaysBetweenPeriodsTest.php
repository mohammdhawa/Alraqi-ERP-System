<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Modules\Attendance\Enums\AttendanceDayState;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceDays;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Attendance\Concerns\PinsADayOff;
use Tests\Feature\HR\Separations\SeparationFixtures;
use Tests\TestCase;

/** Nobody is absent on the days between two periods of work (end-of-service design §10). */
class DaysBetweenPeriodsTest extends TestCase
{
    use PinsADayOff;
    use RefreshDatabase;
    use SeparationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pinEveryDayWorking();
        $this->at('2026-07-15 12:00');
    }

    /** Someone at work again, whose account is on again. */
    private function back(string $lastDay, string $on): Employee
    {
        $employee = $this->returned($lastDay, $on);
        $employee->user()->update(['is_active' => true]);

        return $employee;
    }

    /** @return array<string, int> date => state */
    private function states(Employee $employee): array
    {
        return array_column($this->getJson("/api/attendance/report/employee?employee_id={$employee->id}&from=2026-06-01&to=2026-06-30")->assertOk()->json('data.days'), 'status', 'date');
    }

    private function month(Employee $employee): array
    {
        return collect($this->getJson('/api/attendance/report/monthly?from=2026-06-01&to=2026-06-30')->assertOk()->json('data.rows'))->firstWhere('employee.id', $employee->id);
    }

    public function test_the_days_between_are_off(): void
    {
        $employee = $this->back('2026-06-10', '2026-06-21');
        $this->actingAsScopedUser(['attendance.records.view'], ScopeType::Company);

        foreach ($this->states($employee) as $date => $state) {
            $between = $date > '2026-06-10' && $date < '2026-06-21';
            $this->assertSame(($between ? AttendanceDayState::Off : AttendanceDayState::Absent)->value, $state, $date);
        }
        $row = $this->month($employee);
        $this->assertSame([20, 20], [$row['expected_days'], $row['absent_days']]);
    }

    public function test_a_return_on_the_next_day_leaves_no_gap(): void
    {
        $employee = $this->back('2026-06-10', '2026-06-11');
        $this->actingAsScopedUser(['attendance.records.view'], ScopeType::Company);

        $this->assertSame([AttendanceDayState::Absent->value], array_values(array_unique($this->states($employee))));
        $this->assertSame(30, $this->month($employee)['expected_days']);
    }

    public function test_attendance_recorded_between_is_kept(): void
    {
        $employee = $this->back('2026-06-10', '2026-06-21');
        AttendanceRecord::factory()->checkIn()->create(['employee_id' => $employee->id, 'recorded_at' => '2026-06-15 08:00:00']);
        AttendanceRecord::factory()->checkOut()->create(['employee_id' => $employee->id, 'recorded_at' => '2026-06-15 13:00:00', 'work_hours' => 5.0]);
        $this->actingAsScopedUser(['attendance.records.view'], ScopeType::Company);

        $this->assertSame(AttendanceDayState::CheckedOut->value, $this->states($employee)['2026-06-15']);
        $row = $this->month($employee);
        $this->assertEquals([20, 1, 0, 0, 0, 5.0], [$row['expected_days'], $row['present_days'], $row['late_count'], $row['early_departure_count'], $row['short_count'], $row['total_work_hours']]);
    }

    /** On duty 72 hours from 1 and from 7 October 2026, off between. */
    private function guard(): Employee
    {
        $this->at('2026-10-01 06:00');
        $this->seed(SchedulingSeeder::class);
        $guard = $this->leaver();
        app(ScheduleAssigner::class)->assign($guard, WorkSchedule::where('code', 'GUARD')->sole(), '2026-10-01', '2026-10-01', User::factory()->create());

        return $guard;
    }

    private function onDuty(Employee $guard, string $in, string $out, string $dutyDate, float $hours): void
    {
        AttendanceRecord::factory()->checkIn()->create(['employee_id' => $guard->id, 'recorded_at' => "{$in} 08:00:00", 'shift_date' => $dutyDate]);
        AttendanceRecord::factory()->checkOut()->create(['employee_id' => $guard->id, 'recorded_at' => "{$out} 08:00:00", 'shift_date' => $dutyDate, 'work_hours' => $hours]);
    }

    /** @return array<string, array{0: int, 1: ?float}> date => state, hours */
    private function october(Employee $guard, string $from, string $to): array
    {
        $days = $this->getJson("/api/attendance/report/employee?employee_id={$guard->id}&from={$from}&to={$to}")->assertOk()->json('data.days');

        return array_map(static fn (array $day): array => [$day['status'], $day['work_hours'] === null ? null : (float) $day['work_hours']], array_column($days, null, 'date'));
    }

    /** Their check-in is dated to the duty's first day, which was not theirs to work. */
    public function test_a_guard_back_in_the_middle_of_a_duty(): void
    {
        $guard = $this->guard();
        $this->at('2026-10-20 12:00');
        $this->leftOn($guard, '2026-10-03');
        $this->backOn($guard, '2026-10-08');
        $guard->user()->update(['is_active' => true]);
        $this->onDuty($guard, '2026-10-08', '2026-10-10', '2026-10-07', 48);
        $this->actingAsScopedUser(['attendance.records.view'], ScopeType::Company);

        $in = AttendanceDayState::CheckedOut->value;
        $off = AttendanceDayState::Off->value;
        $this->assertSame(['2026-10-06' => [$off, null], '2026-10-07' => [$off, null], '2026-10-08' => [$in, 24.0], '2026-10-09' => [$in, 24.0], '2026-10-10' => [$off, null]], $this->october($guard, '2026-10-06', '2026-10-10'));
        $row = collect($this->getJson('/api/attendance/report/monthly?from=2026-10-04&to=2026-10-12')->json('data.rows'))->firstWhere('employee.id', $guard->id);
        $this->assertEquals([2, 2, 0, 0, 48.0], [$row['expected_days'], $row['present_days'], $row['absent_days'], $row['late_count'], $row['total_work_hours']]);
    }

    public function test_a_last_duty_reads_the_same_after_the_return(): void
    {
        $guard = $this->guard();
        $this->onDuty($guard, '2026-10-01', '2026-10-04', '2026-10-01', 72);
        $this->at('2026-10-20 12:00');
        $this->leftOn($guard, '2026-10-01');
        $hours = fn (): array => array_map(static fn ($day): array => [$day->state, $day->hours], app(AttendanceDays::class)->for(collect([$guard->fresh()]), '2026-10-01', '2026-10-04')[$guard->id]);
        $before = $hours();
        $this->backOn($guard, '2026-10-19');

        $this->assertSame([24.0, 24.0, 24.0, null], array_column(array_values($before), 1));
        $this->assertSame($before, $hours());
    }

    public function test_the_same_queries_however_many_have_returned(): void
    {
        $this->actingAsScopedUser(['attendance.records.view'], ScopeType::Company);
        $this->back('2026-06-10', '2026-06-21');
        $this->month(Employee::query()->firstOrFail());   // the permission cache is warm from here
        $counts = [];
        foreach ([1, 10] as $more) {
            foreach (range(1, $more) as $ignored) {
                $this->back('2026-06-10', '2026-06-21');
                $this->leaver();
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/attendance/report/monthly?from=2026-06-01&to=2026-06-30')->assertOk();
            $counts[] = count(DB::getQueryLog());
        }

        $this->assertSame($counts[0], $counts[1]);
    }
}
