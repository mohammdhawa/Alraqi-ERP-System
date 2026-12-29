<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Enums\ShiftChangeOrigin;
use App\Modules\Scheduling\Enums\ShiftSwapStatus;
use App\Modules\Scheduling\Models\Shift;
use App\Modules\Scheduling\Models\ShiftChange;
use App\Modules\Scheduling\Models\ShiftSwap;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use App\Modules\Scheduling\Services\ScheduleResolver;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Work shifts piece 2, plan Task 2: a change comes before the schedule (spec
 * §4.1), and no run is longer than six back-to-back shifts (§4.2).
 * 2026-11-14 is a Saturday; 2026-11-20 a Friday.
 */
class ShiftChangeResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-13 10:00:00');
        $this->seed(SchedulingSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function resolver(): ScheduleResolver
    {
        return app(ScheduleResolver::class);
    }

    private function assign(Employee $employee, string $code, string $from, ?string $cycleStart = null): void
    {
        app(ScheduleAssigner::class)->assign($employee, WorkSchedule::where('code', $code)->sole(), $from, $cycleStart, User::factory()->create());
    }

    private function night(): Shift
    {
        return Shift::firstOrCreate(['code' => 'NIGHT'], ['name' => 'الوردية الليلية', 'starts_at' => '22:00', 'duration_minutes' => 480, 'is_active' => true]);
    }

    private function shiftId(string $code): int
    {
        return (int) Shift::where('code', $code)->value('id');
    }

    private function change(Employee $employee, string $date, ?int $shiftId, ShiftChangeOrigin $origin = ShiftChangeOrigin::Hr): ShiftChange
    {
        return ShiftChange::create([
            'employee_id'   => $employee->id,
            'date'          => $date,
            'shift_id'      => $shiftId,
            'origin'        => $origin,
            'shift_swap_id' => $origin === ShiftChangeOrigin::Swap ? $this->anExchange($employee)->id : null,
            'reason'        => $origin === ShiftChangeOrigin::Hr ? 'تكليف' : null,
        ]);
    }

    private function guardFrom1114(): Employee
    {
        $guard = Employee::factory()->create();
        $this->assign($guard, 'GUARD', '2026-11-14', '2026-11-14');

        return $guard;
    }

    public function test_a_change_wins_over_an_assignment(): void
    {
        $employee = Employee::factory()->create();
        $this->assign($employee, 'OFFICE', '2026-11-14');
        $this->change($employee, '2026-11-15', $this->night()->id);

        $shift = $this->resolver()->shiftsFor([$employee->id], '2026-11-15', '2026-11-15')[$employee->id]['2026-11-15'];

        $this->assertSame('2026-11-15 22:00', $shift->startsAt->format('Y-m-d H:i'));
        $this->assertSame('2026-11-16 06:00', $shift->endsAt->format('Y-m-d H:i'));
        $this->assertSame('change', $shift->source);
    }

    public function test_a_change_wins_over_the_default(): void
    {
        $employee = Employee::factory()->create();
        $this->change($employee, '2026-11-20', $this->shiftId('DAY'));

        $this->assertArrayHasKey('2026-11-20', $this->resolver()->shiftsFor([$employee->id], '2026-11-20', '2026-11-20')[$employee->id]);
    }

    public function test_a_null_change_is_a_day_off(): void
    {
        $employee = Employee::factory()->create();
        $this->assign($employee, 'OFFICE', '2026-11-14');
        $this->change($employee, '2026-11-16', null);

        $dates = array_keys($this->resolver()->shiftsFor([$employee->id], '2026-11-15', '2026-11-17')[$employee->id]);

        $this->assertSame(['2026-11-15', '2026-11-17'], $dates);
    }

    public function test_the_calendar_shows_change_and_swap(): void
    {
        $employee = Employee::factory()->create();
        $this->change($employee, '2026-11-15', $this->night()->id);
        $this->change($employee, '2026-11-16', null, ShiftChangeOrigin::Swap);

        $days = $this->resolver()->calendarFor([$employee->id], '2026-11-14', '2026-11-16')[$employee->id];

        $this->assertSame(['default', 'change', 'swap'], array_column($days, 'source'));
        $this->assertNull($days[2]['shift']);
    }

    public function test_a_run_of_six_is_two_duties(): void
    {
        $guard = $this->guardFrom1114();
        foreach (['2026-11-17', '2026-11-18', '2026-11-19'] as $date) {
            $this->change($guard, $date, $this->shiftId('GUARD'));
        }
        $this->change($guard, '2026-11-20', null);

        $first = $this->resolver()->dutyOn($guard, '2026-11-14');
        $second = $this->resolver()->dutyOn($guard, '2026-11-17');

        $this->assertCount(3, $first->shifts);
        $this->assertCount(3, $second->shifts);
        $this->assertSame('2026-11-17', $second->shiftDate());

        $holding = $this->resolver()->dutiesHolding($guard, Carbon::parse('2026-11-18 10:00:00', (string) config('attendance.timezone')));
        $this->assertSame('2026-11-17', $holding[0]->shiftDate());
    }

    public function test_a_seventh_back_to_back_shift_is_a_violation(): void
    {
        $guard = $this->guardFrom1114();
        $guardShift = $this->shiftId('GUARD');

        $this->assertSame(
            'يتجاوز هذا التعديل ست ورديات متتالية للموظف.',
            $this->resolver()->runViolation($guard, ['2026-11-17' => $guardShift, '2026-11-18' => $guardShift, '2026-11-19' => $guardShift]),
        );
        $this->assertNull(
            $this->resolver()->runViolation($guard, ['2026-11-17' => $guardShift, '2026-11-18' => $guardShift, '2026-11-19' => $guardShift, '2026-11-20' => null]),
        );
    }

    public function test_changes_add_one_query_to_a_batch_read(): void
    {
        $people = Employee::factory()->count(20)->create();
        foreach ($people as $person) {
            $this->change($person, '2026-11-15', null);
        }
        $resolver = $this->resolver();

        DB::enableQueryLog();
        $resolver->shiftsFor($people->modelKeys(), '2026-11-01', '2026-11-30');

        // 5 before per-shift rules, plus one eager load of the shifts' rules (spec §3.1),
        // plus the range's official holidays (tasks design §10).
        $this->assertLessThanOrEqual(7, count(DB::getQueryLog()));
    }

    public function test_shift_id_is_set_on_every_expected_shift(): void
    {
        $employee = Employee::factory()->create();
        $this->assign($employee, 'OFFICE', '2026-11-14');
        $this->change($employee, '2026-11-15', $this->night()->id);

        $shifts = $this->resolver()->shiftsFor([$employee->id], '2026-11-14', '2026-11-15')[$employee->id];

        $this->assertSame($this->shiftId('DAY'), $shifts['2026-11-14']->shiftId);
        $this->assertSame($this->night()->id, $shifts['2026-11-15']->shiftId);
    }

    /** An exchange row for a Swap-origin change to point at (the FK, Task 5). */
    private function anExchange(Employee $requester): ShiftSwap
    {
        return ShiftSwap::create(['requester_id' => $requester->id, 'partner_id' => Employee::factory()->create()->id, 'requester_duty_date' => '2026-11-20', 'partner_duty_date' => '2026-11-17', 'status' => ShiftSwapStatus::Approved]);
    }

    /**
     * A schedule's shift is built once per call and shared by everyone on it,
     * so the batch must give each person exactly what they get alone: guards
     * whose cycles began on different days, two schedules in one range, the
     * default, and changes — which are one person's and shared with nobody.
     */
    public function test_a_batch_gives_each_person_what_they_get_alone(): void
    {
        $guard = $this->guardFrom1114();
        $later = Employee::factory()->create();
        $this->assign($later, 'GUARD', '2026-11-14', '2026-11-15');
        $moved = Employee::factory()->create();
        $this->assign($moved, 'GUARD', '2026-11-14', '2026-11-14');
        $this->assign($moved, 'OFFICE', '2026-11-20');
        $office = Employee::factory()->create();
        $this->assign($office, 'OFFICE', '2026-11-14');
        $default = Employee::factory()->create();
        $changed = Employee::factory()->create();
        $this->assign($changed, 'OFFICE', '2026-11-14');
        $this->change($changed, '2026-11-15', $this->night()->id);
        $this->change($changed, '2026-11-16', null);
        $this->change($changed, '2026-11-17', $this->shiftId('GUARD'), ShiftChangeOrigin::Swap);

        $people = [$guard->id, $later->id, $moved->id, $office->id, $default->id, $changed->id];
        $alone = $aloneDays = [];
        foreach ($people as $id) {
            $alone += $this->resolver()->shiftsFor([$id], '2026-11-12', '2026-12-05');
            $aloneDays += $this->resolver()->calendarFor([$id], '2026-11-12', '2026-12-05');
        }

        $this->assertEquals($alone, $this->resolver()->shiftsFor($people, '2026-11-12', '2026-12-05'));
        $this->assertEquals($aloneDays, $this->resolver()->calendarFor($people, '2026-11-12', '2026-12-05'));
        $this->assertNotEquals($alone[$guard->id], $alone[$later->id]);
        $this->assertNotEquals($alone[$office->id], $alone[$changed->id]);
    }

    /** The memo lives for one call: what is written between two reads is seen by the second. */
    public function test_a_change_written_between_two_reads_is_seen(): void
    {
        $employee = Employee::factory()->create();
        $this->assign($employee, 'OFFICE', '2026-11-14');
        $resolver = $this->resolver();
        $this->assertArrayHasKey('2026-11-15', $resolver->shiftsFor([$employee->id], '2026-11-15', '2026-11-15')[$employee->id]);

        $this->change($employee, '2026-11-15', null);

        $this->assertSame([], $resolver->shiftsFor([$employee->id], '2026-11-15', '2026-11-15')[$employee->id]);
    }

    public function test_everyone_on_a_schedule_shares_its_shift(): void
    {
        $people = Employee::factory()->count(2)->create();

        [$one, $two] = array_values($this->resolver()->shiftsFor($people->modelKeys(), '2026-11-15', '2026-11-15'));

        $this->assertSame($one['2026-11-15'], $two['2026-11-15']);
    }
}
