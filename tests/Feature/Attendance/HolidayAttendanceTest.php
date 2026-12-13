<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Modules\Attendance\Enums\AttendanceDayState;
use App\Modules\Attendance\Enums\AttendanceEventType;
use App\Modules\Attendance\Enums\AttendanceRecordStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Auth\Models\Notification;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use App\Shared\Support\NotificationEventCatalogue;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Official holidays in attendance (tasks design §10). 2027-03-20 is a
 * Saturday; 2027-04-01 a Thursday, the holiday. The office day is 09:00–16:00
 * (closing 20:00); the guard's duty from 04-01 runs 08:00 → 04-04 08:00.
 */
class HolidayAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const HOLIDAY = '2027-04-01';

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Storage::fake('local');
        Carbon::setTestNow('2027-03-20 06:00:00');
        $this->seed(SchedulingSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function holiday(): OfficialHoliday
    {
        return OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => self::HOLIDAY, 'ends_on' => self::HOLIDAY]);
    }

    private function person(string $schedule, ?string $cycleStart = null): Employee
    {
        $employee = Employee::factory()->create();
        User::factory()->create(['employee_id' => $employee->id, 'must_change_password' => false]);
        app(ScheduleAssigner::class)->assign($employee, WorkSchedule::where('code', $schedule)->sole(), '2027-03-20', $cycleStart, User::factory()->create());

        return $employee;
    }

    private function in(Employee $employee, string $at, string $shiftDate, array $extra = []): AttendanceRecord
    {
        return AttendanceRecord::factory()->checkIn()->create(['employee_id' => $employee->id, 'recorded_at' => $at, 'shift_date' => $shiftDate] + $extra);
    }

    private function out(Employee $employee, string $at, string $shiftDate, float $hours): AttendanceRecord
    {
        return AttendanceRecord::factory()->checkOut()->create(['employee_id' => $employee->id, 'recorded_at' => $at, 'shift_date' => $shiftDate, 'work_hours' => $hours]);
    }

    /** @return array<string, array<string, mixed>> */
    private function days(Employee $employee, string $from, string $to): array
    {
        return collect($this->grid($employee, $from, $to)->json('data.days'))->keyBy('date')->all();
    }

    private function grid(Employee $employee, string $from, string $to): TestResponse
    {
        return $this->getJson('/api/attendance/report/employee?'.http_build_query(['employee_id' => $employee->id, 'from' => $from, 'to' => $to]))->assertOk();
    }

    private function tick(string $at): void
    {
        Carbon::setTestNow($at);
        $this->artisan('attendance:shift-clock', ['--at' => $at])->assertSuccessful();
    }

    private function reminders(): int
    {
        return Notification::where('type', NotificationEventCatalogue::ATTENDANCE_CHECKOUT_REMINDER)->count();
    }

    public function test_a_holiday_is_off_with_its_name_not_absent(): void
    {
        $this->holiday();
        $office = $this->person('OFFICE');
        Carbon::setTestNow('2027-04-03 10:00:00');
        $this->actingAsAdmin();

        $days = $this->days($office, '2027-03-31', '2027-04-01');
        $this->assertSame(AttendanceDayState::Off->value, $days[self::HOLIDAY]['status']);
        $this->assertSame('عيد الفطر', $days[self::HOLIDAY]['holiday']);
        $this->assertFalse($days[self::HOLIDAY]['working_day']);
        $this->assertSame(AttendanceDayState::Absent->value, $days['2027-03-31']['status']);
        $this->assertNull($days['2027-03-31']['holiday']);

        $summary = $this->grid($office, '2027-03-31', '2027-04-01')->json('data.summary');
        $this->assertSame([1, 1, 1], [$summary['expected_days'], $summary['absent_days'], $summary['off_days']]);

        $row = $this->getJson('/api/attendance/report/monthly?from=2027-03-31&to=2027-04-01')->assertOk()->json('data.rows.0');
        $this->assertSame([1, 1], [$row['expected_days'], $row['absent_days']]);
    }

    public function test_a_guards_holiday_is_a_working_day_without_a_name(): void
    {
        $this->holiday();
        $guard = $this->person('GUARD', self::HOLIDAY);
        Carbon::setTestNow('2027-04-05 10:00:00');
        $this->actingAsAdmin();

        $day = $this->days($guard, self::HOLIDAY, self::HOLIDAY)[self::HOLIDAY];
        $this->assertSame(AttendanceDayState::Absent->value, $day['status']);
        $this->assertNull($day['holiday']);
    }

    public function test_the_employees_own_days_carry_the_holiday(): void
    {
        $this->holiday();
        $office = $this->person('OFFICE');
        Carbon::setTestNow('2027-04-03 10:00:00');
        Sanctum::actingAs(User::where('employee_id', $office->id)->sole());

        $days = collect($this->getJson('/api/me/attendance/days?from=2027-04-01&to=2027-04-01')->assertOk()->json('data.days'))->keyBy('date');
        $this->assertSame('عيد الفطر', $days[self::HOLIDAY]['holiday']);
        $this->assertSame(AttendanceDayState::Off->value, $days[self::HOLIDAY]['status']);
    }

    public function test_a_check_in_on_a_holiday_is_outside_schedule(): void
    {
        $this->holiday();
        $office = $this->person('OFFICE');
        Sanctum::actingAs(User::where('employee_id', $office->id)->sole());
        Carbon::setTestNow(self::HOLIDAY.' 09:05:00');

        $this->postJson('/api/me/attendance', [
            'type'        => AttendanceEventType::CheckIn->value,
            'latitude'    => 33.5,
            'longitude'   => 36.3,
            'selfie'      => UploadedFile::fake()->create('selfie.jpg', 100, 'image/jpeg'),
            'recorded_at' => self::HOLIDAY.' 09:05:00',
        ])->assertCreated()
            ->assertJsonPath('data.shift_date', self::HOLIDAY)
            ->assertJsonPath('data.outside_schedule', true);
    }

    public function test_a_holiday_added_later_keeps_a_recorded_day_present(): void
    {
        $office = $this->person('OFFICE');
        $in = $this->in($office, self::HOLIDAY.' 09:00:00', self::HOLIDAY);
        $this->out($office, self::HOLIDAY.' 16:00:00', self::HOLIDAY, 7.0);
        Carbon::setTestNow('2027-04-03 10:00:00');
        $this->holiday();
        $this->actingAsAdmin();

        $day = $this->days($office, self::HOLIDAY, self::HOLIDAY)[self::HOLIDAY];
        $this->assertSame(AttendanceDayState::CheckedOut->value, $day['status']);
        $this->assertSame($in->id, $day['check_in_id']);
        $this->assertFalse($in->fresh()->outside_schedule);
        $this->assertSame(self::HOLIDAY, $in->fresh()->shift_date->toDateString());
    }

    public function test_an_open_check_in_whose_day_becomes_a_holiday_closes_at_the_end_of_the_date(): void
    {
        $office = $this->person('OFFICE');
        $in = $this->in($office, self::HOLIDAY.' 09:00:00', self::HOLIDAY);
        Carbon::setTestNow(self::HOLIDAY.' 10:00:00');
        $this->holiday();

        $this->tick(self::HOLIDAY.' 16:00:00');
        $this->assertSame(0, $this->reminders());
        $this->tick(self::HOLIDAY.' 20:00:00');
        $this->assertNull($in->fresh()->status);

        $this->tick('2027-04-02 00:00:00');
        $this->assertSame(AttendanceRecordStatus::MissingCheckout, $in->fresh()->status);
    }

    public function test_the_guard_is_still_reminded_and_closed_on_a_holiday(): void
    {
        $this->holiday();
        $guard = $this->person('GUARD', self::HOLIDAY);
        $in = $this->in($guard, self::HOLIDAY.' 08:00:00', self::HOLIDAY);

        $this->tick('2027-04-04 08:00:00');
        $this->assertSame(1, $this->reminders());

        $this->tick('2027-04-04 12:00:00');
        $this->assertSame(AttendanceRecordStatus::MissingCheckout, $in->fresh()->status);
    }
}
