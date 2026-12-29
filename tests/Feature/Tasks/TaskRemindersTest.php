<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Models\Notification;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Services\TaskReminders;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * The 08:00 run (tasks design §11; plan D5–D7).
 */
class TaskRemindersTest extends TestCase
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

    private function remindOn(string $today): array
    {
        Carbon::setTestNow(Carbon::parse($today.' 08:00:00', config('attendance.timezone')));

        return app(TaskReminders::class)->run($today);
    }

    private function noticesOf(string $key, string $type): array
    {
        return Notification::where('user_id', $this->accountOf($this->people[$key])->id)->where('type', $type)->pluck('body')->all();
    }

    public function test_due_on_the_next_working_day_is_reminded_once(): void
    {
        $this->task($this->people['headA1'], $this->people['staff'], ['title' => 'السبت', 'due_date' => '2027-03-20']);
        $this->task($this->people['headA1'], $this->people['staff'], ['title' => 'الاثنين', 'due_date' => '2027-03-22']);

        $counts = $this->remindOn('2027-03-18');

        $this->assertSame(['due_tomorrow' => 1, 'overdue' => 0, 'review_passed' => 0], $counts);
        $this->assertSame(['السبت'], $this->noticesOf('staff', 'task.due_tomorrow'));
    }

    public function test_one_digest_counts_the_overdue_tasks(): void
    {
        foreach (range(1, 3) as $i) {
            $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-16']);
        }
        Task::where('assignee_id', $this->people['staff']->id)->orderBy('id')->get()
            ->each(fn ($task, $i) => $task->forceFill(['status' => $i === 2 ? TaskStatus::Submitted : TaskStatus::InProgress])->save());

        $counts = $this->remindOn('2027-03-18');

        $this->assertSame(1, $counts['overdue']);
        $this->assertSame(['لديك 2 مهام متأخرة.'], $this->noticesOf('staff', 'task.overdue_digest'));
        $this->assertNull(Notification::where('type', 'task.overdue_digest')->sole()->reference_id);
    }

    public function test_nothing_is_sent_on_the_persons_day_off(): void
    {
        $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-16']);
        $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-20']);

        $counts = $this->remindOn('2027-03-19');

        $this->assertSame(0, $counts['due_tomorrow']);
        $this->assertSame(0, $counts['overdue']);
    }

    public function test_review_passing_is_told_once(): void
    {
        $task = $this->task($this->people['headA1'], $this->people['staff']);
        $this->people['headA1']->delete();

        $this->assertSame(1, $this->remindOn('2027-03-16')['review_passed']);
        $this->assertSame(0, $this->remindOn('2027-03-17')['review_passed']);

        $this->assertCount(1, $this->noticesOf('headA', 'task.review_passed'));
        $event = $task->events()->where('type', 'review_passed')->sole();
        $this->assertSame(['from_id' => $this->people['headA1']->id, 'reviewer_id' => $this->people['headA']->id], $event->data);
        $this->assertNull($event->actor_id);
    }

    public function test_the_command_prints_its_counts(): void
    {
        $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-16']);

        $this->artisan('tasks:daily-reminders')
            ->expectsOutputToContain('due_tomorrow: 1')
            ->assertSuccessful();
    }

    public function test_the_command_is_scheduled_at_eight_company_time(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $e): bool => str_ends_with((string) $e->command, 'tasks:daily-reminders'));

        $this->assertSame('0 8 * * *', $event?->expression);
        $this->assertSame(config('attendance.timezone'), $event?->timezone);
    }
}
