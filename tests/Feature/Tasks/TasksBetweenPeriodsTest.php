<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Services\TaskPerformance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\HR\Separations\SeparationFixtures;
use Tests\TestCase;

/** A task due between two periods of work counts for nobody (end-of-service design §10). */
class TasksBetweenPeriodsTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-07-15 12:00');
    }

    private function due(Employee $employee, string $on): Task
    {
        return Task::create(['title' => "مهمة {$on}", 'assigned_by' => $this->approver()->id, 'assignee_id' => $employee->id, 'due_date' => $on, 'original_due_date' => $on]);
    }

    public function test_a_task_due_between_is_not_counted(): void
    {
        $employee = $this->returned('2026-06-10', '2026-06-21');
        foreach (['2026-06-10', '2026-06-11', '2026-06-15', '2026-06-20', '2026-06-21'] as $day) {
            $this->due($employee, $day);
        }
        $performance = app(TaskPerformance::class);

        $this->assertSame(2, $performance->summarise([$employee->id], '2026-06-01', '2026-06-30')[$employee->id]['counted']);
        $this->assertSame(['2026-06-10', '2026-06-21'], array_column($performance->evidence($employee->id, '2026-06-01', '2026-06-30'), 'counted_due'));

        $this->actingAsUserWithPermissions(['tasks.statistics.view']);
        $this->getJson('/api/tasks/statistics?from=2026-06-01&to=2026-06-30')->assertOk()->assertJsonPath('data.totals.counted', 2);
        $this->getJson('/api/tasks/statistics?from=2026-06-11&to=2026-06-20')->assertOk()->assertJsonPath('data.employees', []);
    }

    public function test_the_same_queries_however_many_have_returned(): void
    {
        $performance = app(TaskPerformance::class);
        $this->due($this->returned('2026-06-10', '2026-06-21'), '2026-06-22');
        $performance->summarise(Employee::query()->pluck('id')->all(), '2026-06-01', '2026-06-30');   // the default schedule is read once
        $people = [];
        $counts = [];
        foreach ([2, 10] as $more) {
            foreach (range(1, $more) as $ignored) {
                $people[] = $this->returned('2026-06-10', '2026-06-21');
                $this->due(end($people), '2026-06-22');
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $performance->summarise(array_map(static fn (Employee $one): int => $one->id, $people), '2026-06-01', '2026-06-30');
            $counts[] = count(DB::getQueryLog());
        }

        $this->assertSame($counts[0], $counts[1]);
    }
}
