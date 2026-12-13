<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Services\TaskCalendar;
use App\Modules\Tasks\Support\EffectiveDue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Attendance\Concerns\FakesApprovedLeave;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * The effective due date (tasks design §7, T11): a due date that is not a
 * working day for the assignee moves to the first one after it — computed
 * when read, never stored. OFFICE works Saturday to Thursday; today is Monday
 * 2027-03-15.
 */
class EffectiveDueDateTest extends TestCase
{
    use FakesApprovedLeave;
    use RefreshDatabase;
    use TaskFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTasks();
    }

    protected function tearDown(): void
    {
        $this->tearDownTasks();
        parent::tearDown();
    }

    private function calendar(): TaskCalendar
    {
        return app(TaskCalendar::class);
    }

    private function taskDue(string $date, ?Employee $assignee = null): Task
    {
        return $this->task($this->people['headA1'], $assignee ?? $this->people['staff'], ['due_date' => $date]);
    }

    private function dueOf(string $date): EffectiveDue
    {
        return $this->calendar()->effectiveDue($this->taskDue($date));
    }

    private function timeliness(Task $task, string $today): ?string
    {
        return $this->calendar()->timeliness($task, $this->calendar()->effectiveDue($task), $today);
    }

    public function test_a_due_date_on_a_working_day_stands(): void
    {
        $due = $this->dueOf('2027-03-16');

        $this->assertSame(['2027-03-16', false, null, null], [$due->date, $due->moved, $due->reason, $due->holiday]);
    }

    public function test_a_due_date_on_a_friday_moves_to_saturday(): void
    {
        $due = $this->dueOf('2027-03-19');

        $this->assertSame(['2027-03-20', true, 'day_off'], [$due->date, $due->moved, $due->reason]);
    }

    public function test_a_due_date_on_a_holiday_moves_past_it_and_names_it(): void
    {
        OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-01']);

        $due = $this->dueOf('2027-03-30');

        // 04-02 is a Friday.
        $this->assertSame(['2027-04-03', true, 'holiday', 'عيد الفطر'], [$due->date, $due->moved, $due->reason, $due->holiday]);
    }

    public function test_a_due_date_in_approved_leave_moves_to_the_first_day_back(): void
    {
        $task = $this->taskDue('2027-03-16');
        $this->grantLeave($task->assignee, '2027-03-15', '2027-03-17');

        $due = $this->calendar()->effectiveDue($task);

        $this->assertSame(['2027-03-18', 'leave'], [$due->date, $due->reason]);
    }

    public function test_leave_approved_after_creation_still_moves_the_due_date(): void
    {
        $task = $this->taskDue('2027-03-16');
        $this->assertSame('2027-03-16', $this->calendar()->effectiveDue($task)->date);

        $this->grantLeave($task->assignee, '2027-03-16', '2027-03-16');

        $this->assertSame('2027-03-17', $this->calendar()->effectiveDue($task)->date);
        $this->assertSame('2027-03-16', $task->fresh()->due_date->toDateString(), 'nothing stored moves');
    }

    public function test_past_sixty_days_the_due_date_stands(): void
    {
        $task = $this->taskDue('2027-03-16');
        $this->grantLeave($task->assignee, '2027-03-15', '2027-06-30');

        $due = $this->calendar()->effectiveDue($task);

        $this->assertSame(['2027-03-16', false], [$due->date, $due->moved]);
    }

    public function test_a_guard_on_a_holiday_keeps_the_due_date(): void
    {
        $guard = $this->person($this->units['a1']);
        app(ScheduleAssigner::class)->assign($guard, WorkSchedule::where('code', 'GUARD')->sole(), '2027-03-15', '2027-03-15', User::factory()->create());
        OfficialHoliday::create(['name' => 'عطلة', 'starts_on' => '2027-03-16', 'ends_on' => '2027-03-16']);

        $due = $this->calendar()->effectiveDue($this->taskDue('2027-03-16', $guard));

        $this->assertSame(['2027-03-16', false], [$due->date, $due->moved]);
    }

    public function test_timeliness_reads_done_on_against_the_effective_date(): void
    {
        $task = $this->taskDue('2027-03-19'); // moves to Saturday 03-20

        $task->forceFill(['status' => TaskStatus::Done, 'done_on' => '2027-03-20'])->save();
        $this->assertSame('on_time', $this->timeliness($task, '2027-03-25'));

        $task->forceFill(['done_on' => '2027-03-21'])->save();
        $this->assertSame('late', $this->timeliness($task, '2027-03-25'));

        $task->forceFill(['status' => TaskStatus::InProgress, 'done_on' => null])->save();
        $this->assertSame('overdue', $this->timeliness($task, '2027-03-21'));
        $this->assertNull($this->timeliness($task, '2027-03-20'));

        $task->forceFill(['status' => TaskStatus::Submitted])->save();
        $this->assertNull($this->timeliness($task, '2027-03-25'));
    }

    public function test_a_page_of_dues_costs_the_same_for_one_task_or_ten(): void
    {
        $one = collect([$this->taskDue('2027-03-16')]);
        $third = $this->person($this->units['a1']);
        $ten = collect(range(1, 10))->map(fn (int $i) => $this->taskDue(
            '2027-03-'.(16 + $i),
            [$this->people['staff'], $this->people['staff2'], $third][$i % 3],
        ));

        $count = function ($tasks): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->calendar()->effectiveDues($tasks);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->assertSame($count($one), $count($ten));
    }
}
