<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Enums\SkipReason;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAssignment;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Services\SeparationClosing;
use App\Modules\Leave\Enums\LeaveStatus;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Scheduling\Enums\ShiftSwapStatus;
use App\Modules\Scheduling\Models\Shift;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/** What happens when a service ends (end-of-service design §6). */
class CloseSeparationsTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function close(): void
    {
        $this->artisan('hr:separations-close')->assertSuccessful();
    }

    private function closed(EmployeeSeparation $record): bool
    {
        return $record->fresh()->status === SeparationStatus::Closed;
    }

    public function test_everything_happens_together(): void
    {
        [$unit, $employee, $next] = $this->managerLeaving($this->day());
        $leave = $this->undecidedLeave($employee);
        $swap = $this->undecidedSwap($employee);
        $others = $this->undecidedLeave($this->leaver());
        $token = $employee->user->createToken('phone');

        $this->at($this->day().' 23:59');
        $this->close();
        $this->assertSame(EmployeeStatus::Active, $employee->fresh()->status);

        $this->at($this->day(1).' 00:00');
        $this->close();

        $record = EmployeeSeparation::sole();
        $this->assertSame([SeparationStatus::Closed, '2020-01-01'], [$record->status, $record->starts_on->toDateString()]);
        $this->assertNotNull($record->closed_at);
        $this->assertSame(EmployeeStatus::Terminated, $employee->fresh()->status);
        $this->assertFalse($employee->user->fresh()->is_active);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->assertSame($next->id, (int) $unit->fresh()->manager_id);
        $this->assertEquals(['leaves' => 1, 'swaps' => 1, 'requests' => 0], $record->handover['own_requests']);   // MySQL keeps JSON keys in an order of its own
        $this->assertEquals(
            ['id' => $unit->id, 'name' => $unit->name, 'manager_id' => $next->id, 'manager_name' => $next->full_name, 'vacant' => false, 'unavailable' => false],
            $record->handover['unit'],
        );
        $this->assertSame(LeaveStatus::Cancelled, $leave->fresh()->status);
        $this->assertNull($leave->fresh()->cancelled_by);
        $this->assertSame(ShiftSwapStatus::Withdrawn, $swap->fresh()->status);
        $this->assertSame(2, ApprovalStep::query()->where('skip_reason', SkipReason::RequesterLeft)->count());
        $this->assertSame('أُغلقت بانتهاء خدمة مقدِّم الطلب', SkipReason::RequesterLeft->label());
        $this->assertSame(LeaveStatus::Pending, $others->fresh()->status);
        $this->assertSame($this->day(), $employee->assignments()->sole()->to_date->toDateString());
    }

    public function test_what_they_had_asked_is_closed(): void
    {
        $employee = $this->leaver();
        $this->separationOf($employee, $this->day());
        $request = $this->undecidedRequest($employee);
        $others = $this->undecidedRequest($this->leaver());
        $this->forget();

        $this->at($this->day(1).' 00:00');
        $this->close();

        $this->assertSame(RequestStatus::Withdrawn, $request->refresh()->status);
        $this->assertNotNull($request->decided_at);
        $this->assertSame([null, SkipReason::RequesterLeft], $request->approval->steps->pluck('skip_reason')->all());
        $this->assertSame(1, EmployeeSeparation::sole()->handover['own_requests']['requests']);
        $this->assertSame(0, DB::table('notifications')->where('user_id', $employee->user->id)->count());
        $this->assertSame(RequestStatus::Pending, $others->refresh()->status);
    }

    public function test_what_is_not_closed(): void
    {
        $gone = $this->day(-3);
        $records = [
            $this->separationOf($this->leaver(), $gone, ['status' => SeparationStatus::Pending]),
            $this->separationOf($this->leaver(), $gone, ['status' => SeparationStatus::Cancelled]),
            $this->separationOf($this->leaver(), $gone, ['status' => SeparationStatus::Rejected]),
            $this->separationOf($this->leaver(), $this->day(1)),
        ];
        $this->close();
        foreach ($records as $record) {
            $this->assertNull($record->fresh()->closed_at);
            $this->assertSame(EmployeeStatus::Active, $record->employee->fresh()->status);
        }
    }

    public function test_a_night_shift_is_waited_for(): void
    {
        $night = Shift::create(['code' => 'NIGHT', 'name' => 'ليلية', 'starts_at' => '22:00', 'duration_minutes' => 480]);
        $nights = WorkSchedule::createWithDays(['code' => 'NIGHTS', 'name' => 'ليلي', 'kind' => 1, 'cycle_days' => 7], array_fill(0, 7, $night->id));
        $employee = $this->leaver();
        app(ScheduleAssigner::class)->assign($employee, $nights, $this->day(), null, $this->accountOf(Employee::factory()->create()));
        $record = $this->separationOf($employee, $this->day());

        $this->at($this->day(1).' 01:00');
        $this->close();
        $this->assertFalse($this->closed($record));

        $this->at($this->day(1).' 10:00');
        $this->close();
        $this->assertTrue($this->closed($record));
    }

    public function test_a_missed_run_is_made_up(): void
    {
        $records = array_map(fn (int $ago): EmployeeSeparation => $this->separationOf($this->leaver(), $this->day(-$ago)), [1, 5, 40]);

        $this->close();

        foreach ($records as $record) {
            $this->assertTrue($this->closed($record));
            $this->assertSame($record->last_day->toDateString(), $record->employee->fresh()->termination_date->toDateString());
        }
    }

    public function test_a_late_approval_closes_at_once(): void
    {
        $gm = $this->gm();
        $employee = $this->leaver();
        $this->hr();
        $url = "/api/hr/employees/{$employee->id}/separations";
        $this->postJson($url, ['reason' => 1, 'last_day' => $this->day(1)])->assertCreated();
        $this->at($this->day(3).' 09:00');
        $attended = AttendanceRecord::factory()->checkIn()->create(['employee_id' => $employee->id, 'recorded_at' => now(), 'shift_date' => $this->day(2)]);

        Sanctum::actingAs($gm);
        $step = ApprovalStep::sole();
        $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/approve")->assertOk();

        $record = EmployeeSeparation::sole();
        $this->assertTrue($this->closed($record));
        $this->assertSame($this->day(1), $employee->fresh()->termination_date->toDateString());
        $this->assertSame(EmployeeStatus::Terminated, $employee->fresh()->status);
        $this->assertNotNull($attended->fresh());
    }

    public function test_a_death_yesterday_closes_at_once(): void
    {
        $employee = $this->leaver();
        $this->hr();

        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 6, 'last_day' => $this->day(-1)])
            ->assertCreated()->assertJsonPath('data.state.value', SeparationStatus::Closed->value);

        $this->assertSame(EmployeeStatus::Terminated, $employee->fresh()->status);
    }

    public function test_one_failure_leaves_the_others(): void
    {
        [$unit, $first] = $this->managerLeaving($this->day(-2));
        $second = $this->separationOf($this->leaver(), $this->day(-1));
        $leave = $this->undecidedLeave($first);
        $fails = true;
        EmployeeAssignment::updating(static function (EmployeeAssignment $posting) use ($first, &$fails): void {
            if ($fails && (int) $posting->employee_id === $first->id) {
                throw new RuntimeException('no');
            }
        });

        $this->assertSame(['closed' => 1, 'failed' => 1], app(SeparationClosing::class)->run(now()));

        $record = $first->separations()->sole();
        $this->assertSame(SeparationStatus::Approved, $record->status);
        $this->assertNotNull($record->failed_notified_at);
        $this->assertNull($record->handover);
        $this->assertSame(EmployeeStatus::Active, $first->fresh()->status);
        $this->assertTrue($first->user->fresh()->is_active);
        $this->assertSame($first->id, (int) $unit->fresh()->manager_id);
        $this->assertSame(LeaveStatus::Pending, $leave->fresh()->status);
        $this->assertTrue($this->closed($second));

        $fails = false;
        $this->assertSame(['closed' => 1, 'failed' => 0], app(SeparationClosing::class)->run(now()));
        $this->assertTrue($this->closed($record));
    }

    public function test_closing_twice_does_it_once(): void
    {
        $employee = $this->leaver();
        $record = $this->separationOf($employee, $this->day(-1));
        $stale = $record->fresh();
        $closing = app(SeparationClosing::class);

        $this->assertTrue($closing->close($record, now()));
        $handover = $record->fresh()->handover;
        $this->undecidedLeave($employee);

        $this->assertFalse($closing->close($stale, now()));
        $this->assertSame($handover, $record->fresh()->handover);
    }

    public function test_a_successor_who_cannot_take_it(): void
    {
        $spoil = [
            'manages another'  => fn (Employee $next) => $this->unit('وحدة أخرى')->update(['manager_id' => $next->id]),
            'is leaving'       => fn (Employee $next) => $this->separationOf($next, $this->day(20)),
            'is suspended'     => fn (Employee $next) => $next->update(['status' => EmployeeStatus::Suspended]),
            'has been deleted' => fn (Employee $next) => $next->delete(),
        ];

        foreach ($spoil as $why => $happens) {
            [$unit, $employee, $next] = $this->managerLeaving($this->day(-1));
            $happens($next);
            $this->close();

            $record = $employee->separations()->sole();
            $this->assertTrue($this->closed($record), $why);
            $this->assertNull($unit->fresh()->manager_id, $why);
            $this->assertEquals(
                ['id' => $unit->id, 'name' => $unit->name, 'manager_id' => null, 'manager_name' => null, 'vacant' => true, 'unavailable' => true],
                $record->handover['unit'],
                $why,
            );
        }
    }

    public function test_a_unit_left_empty_on_purpose(): void
    {
        [$unit, $employee] = $this->managerLeaving($this->day(-1), ['next_manager_id' => null, 'leave_vacant' => true]);

        $this->close();

        $this->assertNull($unit->fresh()->manager_id);
        $unit = $employee->separations()->sole()->handover['unit'];
        $this->assertSame([true, false], [$unit['vacant'], $unit['unavailable']]);
    }

    public function test_the_unit_was_given_to_someone_else(): void
    {
        [$unit, $employee] = $this->managerLeaving($this->day(-1));
        $other = $this->leaver();
        $unit->update(['manager_id' => $other->id]);

        $this->close();

        $this->assertSame($other->id, (int) $unit->fresh()->manager_id);
        $this->assertNull($employee->separations()->sole()->handover['unit']);
    }

    public function test_a_posting_after_the_last_day(): void
    {
        $employee = $this->leaver();
        $record = $this->separationOf($employee, $this->day(-5));
        $employee->update(['department_id' => $this->unit('وحدة جديدة')->id]);   // a transfer, dated today
        $this->assertSame(2, $employee->assignments()->count());

        $this->close();

        $this->assertTrue($this->closed($record));
        $last = $employee->assignments()->orderByDesc('id')->first();
        $this->assertSame($last->from_date->toDateString(), $last->to_date->toDateString());
    }

    public function test_editing_a_leaver_opens_no_posting(): void
    {
        $employee = $this->leaver();
        $this->separationOf($employee, $this->day(-1));
        $this->close();

        $employee->refresh()->update(['department_id' => $this->unit('وحدة صُحِّحت')->id]);
        $this->assertSame(1, $employee->assignments()->count());

        $this->actingAsAdmin();
        $this->postJson("/api/hr/employees/{$employee->id}/assignments", ['department_id' => $this->unit('ثالثة')->id, 'reason' => 2, 'from_date' => $this->day()])
            ->assertUnprocessable()->assertJsonPath('message', 'انتهت خدمة هذا الموظف.');
        $this->assertSame(1, $employee->assignments()->count());
    }

    public function test_a_suspended_employee_is_closed_too(): void
    {
        $employee = $this->leaver();
        $this->separationOf($employee, $this->day(-1));
        $employee->update(['status' => EmployeeStatus::Suspended]);

        $this->close();

        $this->assertSame(EmployeeStatus::Terminated, $employee->fresh()->status);
    }

    /** What they had recorded about others waits for someone else to take it back (plan S1). */
    public function test_what_a_leaver_recorded_stays(): void
    {
        $this->gm();
        $hr = $this->hr();
        $this->postJson('/api/hr/employees/'.$this->leaver()->id.'/separations', ['reason' => 1, 'last_day' => $this->day(30)])->assertCreated();
        $this->separationOf($hr->employee, $this->day(-1));

        $this->close();

        $this->assertSame(EmployeeStatus::Terminated, $hr->employee->fresh()->status);
        $this->assertSame(ApprovalStatus::Pending, Approval::sole()->status);
    }

    public function test_it_runs_every_hour(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('hr:separations-close')->assertSuccessful();
    }

    /**
     * On MySQL the first plain read of a transaction fixes what it sees: one
     * before the lock let a run that had waited close what HR had just
     * cancelled. SQLite cannot show that, so this watches the order.
     */
    public function test_nothing_is_read_before_the_employee_is_locked(): void
    {
        $this->separationOf($this->leaver(), $this->day(-1));
        $record = EmployeeSeparation::sole();
        $known = [];
        Event::listen(static function (TransactionBeginning $event) use ($record, &$known): void {
            $known[] = $record->relationLoaded('employee');
        });

        $this->assertTrue(app(SeparationClosing::class)->close($record, now()));

        $this->assertTrue($known[0], 'Whoever leaves is read before the transaction begins.');
    }
}
