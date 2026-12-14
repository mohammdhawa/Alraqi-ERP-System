<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\SubmissionOutcome;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Services\TaskPerformance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Attendance\Concerns\FakesApprovedLeave;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * What the evaluation reads (tasks design §9.1; plan F1–F3, Q13, Q15). Today
 * is Monday 2027-03-15; OFFICE works Saturday to Thursday.
 */
class TaskPerformanceTest extends TestCase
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

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function summarise(array $ids, string $from, string $to): array
    {
        return app(TaskPerformance::class)->summarise($ids, $from, $to);
    }

    /** @return array<string, mixed> */
    private function rowOf(Employee $employee, string $from, string $to): array
    {
        return $this->summarise([$employee->id], $from, $to)[$employee->id];
    }

    /** @param  array<string, mixed>  $state */
    private function due(string $date, array $state = [], ?Employee $assignee = null): Task
    {
        return $this->dueTask($this->people['headA1'], $assignee ?? $this->people['staff'], $date, $state);
    }

    /** @return array<string, mixed> */
    private function done(string $on): array
    {
        return ['status' => TaskStatus::Done, 'done_on' => $on, 'done_at' => $on.' 10:00:00'];
    }

    public function test_the_summary_counts_by_effective_due_date(): void
    {
        $this->due('2027-03-12', $this->done('2027-03-13'));

        $this->assertSame(0, $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-12')['counted']);

        $row = $this->rowOf($this->people['staff'], '2027-03-13', '2027-03-31');
        $this->assertSame([1, 1], [$row['counted'], $row['on_time']]);
    }

    public function test_on_time_late_and_not_done_give_the_ratio(): void
    {
        $this->due('2027-03-01', $this->done('2027-03-01'));
        $this->due('2027-03-02', $this->done('2027-03-02'));
        $this->due('2027-03-03', $this->done('2027-03-08'));
        $this->due('2027-03-04');

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-14');

        $this->assertSame(
            ['counted' => 4, 'on_time' => 2, 'late' => 1, 'not_done' => 1, 'ratio' => 0.625, 'applicable' => true],
            array_intersect_key($row, array_flip(['counted', 'on_time', 'late', 'not_done', 'ratio', 'applicable'])),
        );
    }

    public function test_done_after_the_period_is_late_not_undone(): void
    {
        $this->due('2027-03-01', $this->done('2027-03-10'));

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-05');

        $this->assertSame([1, 0], [$row['late'], $row['not_done']]);
    }

    public function test_a_task_not_yet_due_waits_as_upcoming(): void
    {
        $this->due('2027-03-20');
        $this->due('2027-03-15');

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-31');
        $this->assertSame([0, 2], [$row['counted'], $row['upcoming']]);

        $this->due('2027-03-20', $this->done('2027-03-15'));

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-31');
        $this->assertSame([1, 1, 2], [$row['counted'], $row['on_time'], $row['upcoming']]);
    }

    public function test_cancelled_and_deleted_tasks_are_out(): void
    {
        $this->due('2027-03-01', ['status' => TaskStatus::Cancelled, 'cancelled_at' => '2027-03-02 10:00:00']);
        $this->due('2027-03-02')->delete();

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-14');

        $this->assertSame([0, 1, 0, 0], [$row['counted'], $row['cancelled_excluded'], $row['not_done'], $row['upcoming']]);
    }

    public function test_pending_review_is_part_of_not_done(): void
    {
        $this->due('2027-03-01', ['status' => TaskStatus::Submitted]);

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-14');

        $this->assertSame([1, 1, 1], [$row['counted'], $row['not_done'], $row['pending_review']]);
    }

    public function test_returns_and_approved_extensions_are_summed_over_counted_tasks(): void
    {
        foreach (['2027-03-01', '2027-03-25'] as $date) {
            $task = $this->due($date);
            $this->returnTwice($task);
            $this->extend($task, ExtensionStatus::Approved);
            $this->extend($task, ExtensionStatus::Rejected);
        }

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-31');

        $this->assertSame([1, 1, 2, 1], [$row['counted'], $row['upcoming'], $row['returns'], $row['extensions_approved']]);
    }

    public function test_fewer_than_three_is_not_applicable_and_every_id_has_a_row(): void
    {
        $this->due('2027-03-01', $this->done('2027-03-01'));
        $this->due('2027-03-02', $this->done('2027-03-02'));

        $rows = $this->summarise([$this->people['staff']->id, $this->people['staffB']->id], '2027-03-01', '2027-03-14');

        $this->assertSame([$this->people['staff']->id, $this->people['staffB']->id], array_keys($rows));
        $this->assertSame([2, 1.0, false], [$rows[$this->people['staff']->id]['counted'], $rows[$this->people['staff']->id]['ratio'], $rows[$this->people['staff']->id]['applicable']]);
        $this->assertSame([0, null, false], [$rows[$this->people['staffB']->id]['counted'], $rows[$this->people['staffB']->id]['ratio'], $rows[$this->people['staffB']->id]['applicable']]);
    }

    public function test_a_locked_task_keeps_its_due_and_result_at_the_lock(): void
    {
        // Wednesday 03-03, a working day; leave on it approved after the lock
        // would move it to Thursday 03-04, out of the approved period.
        $this->due('2027-03-03', ['locked_at' => '2027-03-10 10:00:00', 'locked_due' => '2027-03-03', 'locked_outcome' => 'not_done'] + $this->done('2027-03-12'));
        $this->due('2027-03-02', ['locked_at' => '2027-03-10 10:00:00', 'locked_due' => '2027-03-02', 'locked_outcome' => 'on_time'] + $this->done('2027-03-02'));
        $this->grantLeave($this->people['staff'], '2027-03-03', '2027-03-03');

        $row = $this->rowOf($this->people['staff'], '2027-03-01', '2027-03-03');

        $this->assertSame([2, 1, 0, 1], [$row['counted'], $row['on_time'], $row['late'], $row['not_done']]);
    }

    private function returnTwice(Task $task): void
    {
        foreach ([1, 2] as $i) {
            $task->submissions()->forceCreate([
                'submitted_by'  => $this->people['staff']->id,
                'submitted_at'  => '2027-03-0'.$i.' 09:00:00',
                'submitted_on'  => '2027-03-0'.$i,
                'outcome'       => SubmissionOutcome::Returned,
                'return_reason' => 'ناقص',
            ]);
        }
    }

    private function extend(Task $task, ExtensionStatus $status): void
    {
        $task->extensions()->forceCreate([
            'requested_by'       => $this->people['staff']->id,
            'from_due_date'      => '2027-02-28',
            'requested_due_date' => $task->due_date->toDateString(),
            'reason'             => 'ضغط عمل',
            'status'             => $status,
        ]);
    }
}
