<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Attendance\Enums\AttendanceRecordStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\ProposedScores;
use App\Modules\Performance\Support\Proposal;
use App\Modules\Scheduling\Models\OfficialHoliday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Attendance\Concerns\FakesApprovedLeave;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

class ProposedScoresTest extends TestCase
{
    use EntryFixtures;
    use FakesApprovedLeave;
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

    private function evaluation(Employee $employee): PerformanceEvaluation
    {
        if (PerformanceEvaluation::query()->doesntExist()) {
            $this->started();
        }

        return PerformanceEvaluation::query()->where('employee_id', $employee->id)->firstOrFail();
    }

    private function attendance(Employee $employee): Proposal
    {
        $evaluation = $this->evaluation($employee);

        return app(ProposedScores::class)->attendance(collect([$evaluation]))[$evaluation->id];
    }

    private function tasks(Employee $employee): Proposal
    {
        $evaluation = $this->evaluation($employee);

        return app(ProposedScores::class)->tasks(collect([$evaluation]))[$evaluation->id];
    }

    /** @return array{int, int, int, int} absences, late, early, missing check-outs */
    private function counts(Proposal $proposal): array
    {
        return [$proposal->figures['absences'], $proposal->figures['late'], $proposal->figures['early'], $proposal->figures['missing_checkouts']];
    }

    public function test_absences_lateness_and_early_leaving_are_counted(): void
    {
        $staff = $this->people['staff'];
        $this->attend($staff, ['2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07']);
        $this->attendDuty($staff, '2027-01-05', late: 20);
        $this->attendDuty($staff, '2027-01-06', early: 30);
        $this->attendDuty($staff, '2027-01-07', late: 16, early: 40);

        $proposal = $this->attendance($staff);

        $this->assertSame([1, 2, 2, 0], $this->counts($proposal));
        $this->assertSame([4, true, true], [$proposal->score, $proposal->applicable, $proposal->figures['can_record']]);
        $this->assertSame([
            ['date' => '2027-01-04', 'kind' => 'absent', 'minutes' => null],
            ['date' => '2027-01-05', 'kind' => 'late', 'minutes' => 20],
            ['date' => '2027-01-06', 'kind' => 'early', 'minutes' => 30],
            ['date' => '2027-01-07', 'kind' => 'late', 'minutes' => 16],
            ['date' => '2027-01-07', 'kind' => 'early', 'minutes' => 40],
        ], $proposal->figures['days']);
    }

    public function test_inside_the_grace_is_neither_late_nor_early(): void
    {
        $staff = $this->people['staff'];
        $this->attend($staff, ['2027-01-05']);
        $this->attendDuty($staff, '2027-01-05', late: 15, early: 15);

        $proposal = $this->attendance($staff);
        $this->assertSame([0, 0, 0, 0], $this->counts($proposal));
        $this->assertSame(5, $proposal->score);
    }

    public function test_a_refused_day_is_an_absence_and_leave_is_not(): void
    {
        $staff = $this->people['staff'];
        OfficialHoliday::create(['name' => 'عطلة', 'starts_on' => '2027-01-12', 'ends_on' => '2027-01-12']);
        $this->grantLeave($staff, '2027-01-10', '2027-01-10');
        $this->grantLeave($staff, '2027-01-11', '2027-01-11', excuse: true);
        $this->attend($staff, ['2027-01-05', '2027-01-10', '2027-01-11']);
        $this->attendDuty($staff, '2027-01-05', checkout: false)->forceFill(['rejected_at' => now(), 'rejection_reason' => 1])->saveQuietly();

        $proposal = $this->attendance($staff);
        $this->assertSame([1, 0, 0, 0], $this->counts($proposal));
        $this->assertSame([['date' => '2027-01-05', 'kind' => 'absent', 'minutes' => null]], $proposal->figures['days']);
    }

    public function test_a_guards_missed_duty_is_three_absences(): void
    {
        $guard = $this->people['staff2'];
        $this->makeGuard($guard);
        $this->attend($guard, ['2027-01-07']);

        $proposal = $this->attendance($guard);
        $this->assertSame([3, 0, 0, 0], $this->counts($proposal));
        $this->assertSame(2, $proposal->score);
    }

    public function test_a_missing_checkout_is_one_early_departure_a_duty(): void
    {
        $guard = $this->people['staff2'];
        $this->makeGuard($guard);
        $this->attend($guard, ['2027-01-07']);
        $this->attendDuty($guard, '2027-01-07', missing: true);

        $proposal = $this->attendance($guard);
        $this->assertSame([0, 0, 0, 1], $this->counts($proposal));
        $this->assertSame([['date' => '2027-01-07', 'kind' => 'missing_checkout', 'minutes' => null]], $proposal->figures['days']);
        $this->assertSame(5, $proposal->score);
    }

    public function test_a_day_off_they_came_to_is_never_held_against_them(): void
    {
        $staff = $this->people['staff'];
        $this->attend($staff);
        foreach (['2027-01-08', '2027-01-15', '2027-01-22'] as $friday) {
            AttendanceRecord::factory()->checkIn()->create([
                'employee_id' => $staff->id, 'recorded_at' => "{$friday} 10:00:00", 'shift_date' => $friday, 'status' => AttendanceRecordStatus::MissingCheckout,
            ]);
        }

        $proposal = $this->attendance($staff);
        $this->assertSame([[0, 0, 0, 0], [], 5], [$this->counts($proposal), $proposal->figures['days'], $proposal->score]);
    }

    public function test_a_duty_across_two_quarters_counts_in_the_first(): void
    {
        $guard = $this->people['staff2'];
        $this->makeGuard($guard, '2026-12-31');
        // Duties start every six days from December 31st: the last of the quarter on March 31st.
        $this->attend($guard, ['2027-03-31'], '2027-01-01', '2027-06-30');
        $this->attendDuty($guard, '2027-03-31', missing: true);

        $first = $this->started();
        $this->today('2027-07-03');
        $second = $this->started($this->cycle([], 2027, 2));

        $missing = function (PerformanceEvaluation $evaluation): int {
            return app(ProposedScores::class)->attendance(collect([$evaluation]))[$evaluation->id]->figures['missing_checkouts'];
        };
        $this->assertSame(1, $missing($this->evaluationOf('staff2', $first)));
        $this->assertSame(0, $missing($this->evaluationOf('staff2', $second)));
    }

    public function test_coming_on_an_excused_day_is_never_late(): void
    {
        $staff = $this->people['staff'];
        $this->grantLeave($staff, '2027-01-05', '2027-01-06', excuse: true);
        $this->attend($staff, ['2027-01-05', '2027-01-06']);
        $this->attendDuty($staff, '2027-01-05', late: 120, early: 60);
        $this->attendDuty($staff, '2027-01-06', missing: true);

        $this->assertSame([0, 0, 0, 0], $this->counts($this->attendance($staff)));
    }

    public function test_only_their_own_days_count(): void
    {
        $hired = $this->person($this->units['a1'], ['hire_date' => '2027-02-06']);
        $this->attend($hired, from: '2027-02-06');
        $leaver = $this->person($this->units['a1'], ['termination_date' => '2027-03-10']);
        $this->attend($leaver, to: '2027-03-10');
        $guard = $this->people['staff2'];
        $guard->update(['hire_date' => '2027-01-08']);
        $this->makeGuard($guard);
        // The duty of January 7th to 9th began before they did.
        $this->attend($guard, ['2027-01-01', '2027-01-07']);
        foreach (['2027-03-01', '2027-03-02', '2027-03-03'] as $date) {
            $this->dueTask($leaver, $date, doneOn: $date);
        }
        $this->dueTask($leaver, '2027-03-20');

        $this->assertSame([0, 0, 0, 0], $this->counts($this->attendance($hired)));
        $this->assertSame([0, 0, 0, 0], $this->counts($this->attendance($leaver)));
        $this->assertSame([2, 0, 0, 0], $this->counts($this->attendance($guard)));
        $tasks = $this->tasks($leaver);
        $this->assertSame([3, 5], [$tasks->figures['counted'], $tasks->score]);
    }

    public function test_an_account_that_cannot_record_gives_no_proposal(): void
    {
        $staff = $this->people['staff'];
        $this->accountOf($staff)->update(['is_active' => false]);

        $none = $this->attendance($staff);
        $this->assertSame([null, false, true], [$none->score, $none->figures['can_record'], $none->applicable]);

        $this->attend($staff);
        $this->assertSame([5, true], [$this->attendance($staff)->score, $this->attendance($staff)->figures['can_record']]);

        AttendanceRecord::query()->where('employee_id', $staff->id)->delete();
        $this->accountOf($staff)->update(['is_active' => true]);
        $this->assertSame([1, 77], [$this->attendance($staff)->score, $this->attendance($staff)->figures['absences']]);
    }

    public function test_fewer_than_three_tasks_do_not_apply(): void
    {
        $staff = $this->people['staff'];
        $this->tasksOnTime($staff, 2);

        $two = $this->tasks($staff);
        $this->assertSame([null, false, 2], [$two->score, $two->applicable, $two->figures['counted']]);

        $this->dueTask($staff, '2027-03-01', doneOn: '2027-03-02');
        $three = $this->tasks($staff);
        $this->assertSame([3, true], [$three->score, $three->applicable]);
        $this->assertSame(
            ['counted' => 3, 'on_time' => 2, 'late' => 1, 'not_done' => 0, 'pending_review' => 0, 'ratio' => 83.33],
            $three->figures,
        );
    }

    public function test_a_page_costs_the_same_queries_as_one_person(): void
    {
        $this->started();
        $five = PerformanceEvaluation::query()->limit(5)->get();
        $count = function ($evaluations): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(ProposedScores::class)->attendance($evaluations);
            app(ProposedScores::class)->tasks($evaluations);

            return count(DB::getQueryLog());
        };

        $one = $count(PerformanceEvaluation::query()->limit(1)->get());
        $this->assertLessThanOrEqual($one + 2, $count($five));
    }
}
