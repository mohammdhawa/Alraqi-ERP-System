<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Models\Notification;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\Tasks\Enums\SeriesStopReason;
use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSeries;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * Making occurrences, skipping and stopping (tasks design §8; plan Q8, E1–E5).
 */
class OccurrenceGenerationTest extends TestCase
{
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

    private function weekly(array $input = []): TaskSeries
    {
        return $this->series($this->people['headA1'], $this->people['staff'], $input);
    }

    /** @return array<int, string> */
    private function dues(TaskSeries $series): array
    {
        return $series->occurrences()->pluck('original_due_date')->map->toDateString()->all();
    }

    public function test_an_occurrence_appears_six_days_ahead(): void
    {
        $series = $this->weekly();

        $this->assertSame(['generated' => 1, 'skipped' => 0, 'stopped' => 0], $this->generateOn('2027-03-15'));
        $this->assertSame(['2027-03-18'], $this->dues($series));

        $task = $series->occurrences()->sole();
        $this->assertSame('تقرير أسبوعي', $task->title);
        $this->assertSame('2027-03-18', $task->due_date->toDateString());
        $this->assertSame($this->units['a1']->id, $task->department_id);
        $this->assertSame($this->people['headA1']->id, $task->assigned_by);
        $event = $task->events()->sole();
        $this->assertSame('created', $event->type->value);
        $this->assertNull($event->actor_id);
        $this->assertSame(['series_id' => $series->id], $event->data);
        $this->assertSame(['task.assigned'], $this->notificationsOf($this->people['staff']));
        $this->assertSame('2027-03-18', $series->fresh()->last_generated_due->toDateString());

        $this->generateOn('2027-03-19');
        $this->assertSame(['2027-03-18', '2027-03-25'], $this->dues($series));
    }

    public function test_a_monthly_occurrence_appears_seven_days_ahead(): void
    {
        $series = $this->weekly(['frequency' => TaskFrequency::Monthly, 'weekday' => null, 'day_of_month' => 22]);

        $this->generateOn('2027-03-14');
        $this->assertSame([], $this->dues($series));

        $this->generateOn('2027-03-15');
        $this->assertSame(['2027-03-22'], $this->dues($series));
    }

    public function test_running_twice_makes_one_occurrence(): void
    {
        $series = $this->weekly();

        $this->generateOn('2027-03-15');
        $this->assertSame(['generated' => 0, 'skipped' => 0, 'stopped' => 0], $this->generateOn('2027-03-15'));

        $this->assertSame(['2027-03-18'], $this->dues($series));
        $this->assertSame(['task.assigned'], $this->notificationsOf($this->people['staff']));
    }

    public function test_missed_days_are_not_back_filled(): void
    {
        $series = $this->weekly(['starts_on' => '2027-03-01', 'last_generated_due' => '2027-03-04']);

        $this->generateOn('2027-03-15');

        $this->assertSame(['2027-03-18'], $this->dues($series));
    }

    public function test_a_suspended_assignee_is_skipped_and_resumes(): void
    {
        $series = $this->weekly();
        $this->people['staff']->update(['status' => EmployeeStatus::Suspended]);

        $this->assertSame(['generated' => 0, 'skipped' => 1, 'stopped' => 0], $this->generateOn('2027-03-15'));
        $this->assertFalse($series->fresh()->isStopped());

        $this->people['staff']->update(['status' => EmployeeStatus::Active]);
        $this->generateOn('2027-03-19');

        $this->assertSame(['2027-03-25'], $this->dues($series));
    }

    public function test_a_terminated_assignee_stops_the_series_once(): void
    {
        $series = $this->weekly();
        $this->people['staff']->update(['status' => EmployeeStatus::Terminated]);

        $this->assertSame(['generated' => 0, 'skipped' => 0, 'stopped' => 1], $this->generateOn('2027-03-15'));
        $series->refresh();
        $this->assertTrue($series->isStopped());
        $this->assertSame(SeriesStopReason::AssigneeLeft, $series->stop_reason);
        $this->assertNull($series->stopped_by);

        $this->generateOn('2027-03-16');
        $notices = Notification::where('user_id', $this->accountOf($this->people['headA1'])->id)->where('type', 'task.series_stopped')->get();
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('انتهت خدمة المنفّذ', (string) $notices->sole()->body);
        $this->assertSame($series->id, (int) $notices->sole()->reference_id);
        $this->assertSame(0, Task::count());
    }

    public function test_a_series_stops_when_the_assigner_no_longer_manages_the_assignee(): void
    {
        $series = $this->weekly();
        $this->people['staff']->update(['department_id' => $this->units['b']->id]);

        $this->generateOn('2027-03-15');

        $this->assertSame(SeriesStopReason::AssignerCannotAssign, $series->fresh()->stop_reason);
        $this->assertSame([], $this->dues($series));
    }

    public function test_an_unavailable_collaborator_is_left_off(): void
    {
        $series = $this->weekly(['collaborator_ids' => [$this->people['staffB']->id, $this->people['staff2']->id]]);
        $this->people['staff2']->update(['status' => EmployeeStatus::Suspended]);

        $this->generateOn('2027-03-15');

        $this->assertSame([$this->people['staffB']->id], $series->occurrences()->sole()->collaborators()->pluck('employee_id')->all());
        $this->assertSame([$this->people['staffB']->id, $this->people['staff2']->id], $series->fresh()->collaborator_ids);
    }

    public function test_the_command_runs_at_eight_before_the_reminders(): void
    {
        $events = collect(app(Schedule::class)->events())->values();
        $index = function (string $command) use ($events): ?int {
            $found = $events->search(fn (Event $e): bool => str_ends_with((string) $e->command, $command));

            return $found === false ? null : $found;
        };

        $generate = $events[$index('tasks:generate-occurrences')] ?? null;
        $this->assertSame('0 8 * * *', $generate?->expression);
        $this->assertSame(config('attendance.timezone'), $generate?->timezone);
        $this->assertLessThan($index('tasks:daily-reminders'), $index('tasks:generate-occurrences'));

        $this->weekly();
        $this->artisan('tasks:generate-occurrences')->expectsOutputToContain('generated: 1')->assertSuccessful();
    }

    public function test_an_ended_series_is_left_alone_and_never_stops(): void
    {
        $series = $this->weekly(['ends_on' => '2027-03-20']);
        $this->generateOn('2027-03-15');
        $this->people['staff']->update(['status' => EmployeeStatus::Terminated]);

        $this->assertSame(['generated' => 0, 'skipped' => 0, 'stopped' => 0], $this->generateOn('2027-06-01'));

        $this->assertFalse($series->fresh()->isStopped());
        $this->assertNotContains('task.series_stopped', $this->notificationsOf($this->people['headA1']));
    }
}
