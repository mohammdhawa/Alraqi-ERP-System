<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Modules\Attendance\Contracts\ExpectedShifts;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Enums\ShiftChangeOrigin;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Models\Shift;
use App\Modules\Scheduling\Models\ShiftChange;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Official holidays in the schedule resolver (tasks design §10): on a holiday
 * a schedule that observes holidays gives no shift; HR's one-off change still
 * wins; the guards' cycle keeps running. 2027-03-20 and 03-27 are Saturdays;
 * 2027-04-01 a Thursday.
 */
class ScheduleResolverHolidayTest extends TestCase
{
    use RefreshDatabase;

    private const HOLIDAY = '2027-04-01';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-03-20 06:00:00');
        $this->seed(SchedulingSeeder::class);
        OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => self::HOLIDAY, 'ends_on' => self::HOLIDAY]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function shifts(): ExpectedShifts
    {
        return app(ExpectedShifts::class);
    }

    private function assigned(string $code, ?string $cycleStart = null): Employee
    {
        $employee = Employee::factory()->create();
        app(ScheduleAssigner::class)->assign($employee, WorkSchedule::where('code', $code)->sole(), '2027-03-20', $cycleStart, User::factory()->create());

        return $employee;
    }

    /** @return list<string> */
    private function dates(Employee $employee, string $from, string $to): array
    {
        return array_keys($this->shifts()->shiftsFor([$employee->id], $from, $to)[$employee->id] ?? []);
    }

    public function test_an_office_day_on_a_holiday_has_no_shift(): void
    {
        $office = $this->assigned('OFFICE');

        $this->assertSame(['2027-03-31', '2027-04-03'], $this->dates($office, '2027-03-31', '2027-04-03'));
    }

    public function test_the_default_schedule_observes_holidays(): void
    {
        $nobody = Employee::factory()->create();

        $this->assertSame([], $this->dates($nobody, self::HOLIDAY, self::HOLIDAY));
    }

    public function test_the_guard_cycle_keeps_its_shift_on_a_holiday(): void
    {
        $guard = $this->assigned('GUARD', self::HOLIDAY);

        $this->assertSame([self::HOLIDAY, '2027-04-02', '2027-04-03'], $this->dates($guard, self::HOLIDAY, '2027-04-04'));
    }

    public function test_a_schedule_switched_off_ignores_holidays(): void
    {
        WorkSchedule::where('code', 'OFFICE')->sole()->update(['observes_holidays' => false]);
        $office = $this->assigned('OFFICE');

        $this->assertSame([self::HOLIDAY], $this->dates($office, self::HOLIDAY, self::HOLIDAY));
    }

    public function test_a_change_on_a_holiday_wins(): void
    {
        $office = $this->assigned('OFFICE');
        ShiftChange::create([
            'employee_id' => $office->id,
            'date'        => self::HOLIDAY,
            'shift_id'    => Shift::where('code', 'DAY')->value('id'),
            'origin'      => ShiftChangeOrigin::Hr,
            'reason'      => 'مناوبة العيد',
            'created_by'  => User::factory()->create()->id,
        ]);

        $shift = $this->shifts()->shiftsFor([$office->id], self::HOLIDAY, self::HOLIDAY)[$office->id][self::HOLIDAY];
        $this->assertSame(['DAY', 'change'], [$shift->code, $shift->source]);
        $this->assertSame([], $this->shifts()->holidaysFor([$office->id], self::HOLIDAY, self::HOLIDAY)[$office->id]);
    }

    /** One call shares each schedule's shifts between people: a holiday, or a change on it, stays its own person's. */
    public function test_people_read_together_each_keep_their_own_holiday(): void
    {
        $called = $this->assigned('OFFICE');
        ShiftChange::create([
            'employee_id' => $called->id,
            'date'        => self::HOLIDAY,
            'shift_id'    => Shift::where('code', 'DAY')->value('id'),
            'origin'      => ShiftChangeOrigin::Hr,
            'reason'      => 'مناوبة العيد',
            'created_by'  => User::factory()->create()->id,
        ]);
        $guard = $this->assigned('GUARD', self::HOLIDAY);
        $office = $this->assigned('OFFICE');
        $nobody = Employee::factory()->create();
        $otherGuard = $this->assigned('GUARD', self::HOLIDAY);

        $dates = array_map('array_keys', $this->shifts()->shiftsFor([$called->id, $guard->id, $office->id, $nobody->id, $otherGuard->id], '2027-03-31', '2027-04-03'));

        $this->assertSame([
            $called->id     => ['2027-03-31', self::HOLIDAY, '2027-04-03'],
            $guard->id      => [self::HOLIDAY, '2027-04-02', '2027-04-03'],
            $office->id     => ['2027-03-31', '2027-04-03'],
            $nobody->id     => ['2027-03-31', '2027-04-03'],
            $otherGuard->id => [self::HOLIDAY, '2027-04-02', '2027-04-03'],
        ], $dates);
    }

    public function test_working_days_between_skips_the_holiday(): void
    {
        $office = $this->assigned('OFFICE');

        $this->assertSame(5, $this->shifts()->workingDaysBetween($office, '2027-03-27', self::HOLIDAY));
    }

    public function test_a_check_in_on_a_holiday_finds_no_duty(): void
    {
        $office = $this->assigned('OFFICE');

        $this->assertSame([], $this->shifts()->dutiesHolding($office, Carbon::parse(self::HOLIDAY.' 09:05', (string) config('attendance.timezone'))));
        $this->assertNull($this->shifts()->dutyOn($office, self::HOLIDAY));
    }

    public function test_holidays_for_names_only_the_days_it_took(): void
    {
        $office = $this->assigned('OFFICE');
        $guard = $this->assigned('GUARD', self::HOLIDAY);

        $this->assertSame(
            [$office->id => [self::HOLIDAY => 'عيد الفطر'], $guard->id => []],
            $this->shifts()->holidaysFor([$office->id, $guard->id], '2027-03-31', '2027-04-02'),
        );
    }

    public function test_a_holiday_on_a_weekly_day_off_is_named_too(): void
    {
        OfficialHoliday::create(['name' => 'جمعة', 'starts_on' => '2027-04-02', 'ends_on' => '2027-04-02']);
        $office = $this->assigned('OFFICE');

        $this->assertSame([self::HOLIDAY => 'عيد الفطر', '2027-04-02' => 'جمعة'], $this->shifts()->holidaysFor([$office->id], self::HOLIDAY, '2027-04-02')[$office->id]);
    }

    public function test_a_range_cuts_a_holiday(): void
    {
        OfficialHoliday::query()->delete();
        OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-02']);
        $office = $this->assigned('OFFICE');

        $this->assertSame(
            [self::HOLIDAY => 'عيد الفطر', '2027-04-02' => 'عيد الفطر'],
            $this->shifts()->holidaysFor([$office->id], self::HOLIDAY, '2027-04-30')[$office->id],
        );
    }

    public function test_holidays_for_a_range_without_a_holiday_reads_only_the_calendar(): void
    {
        $office = $this->assigned('OFFICE');

        DB::enableQueryLog();
        $result = $this->shifts()->holidaysFor([$office->id], '2027-05-01', '2027-07-31');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame([$office->id => []], $result);
        $this->assertSame(1, $queries, 'a month with no holiday must not resolve everyone a second time');
    }
}
