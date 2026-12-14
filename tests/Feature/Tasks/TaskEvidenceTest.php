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
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * The evidence beside the proposed score (tasks design §9.2; plan F4): the
 * counted tasks of one employee and period, with their returns and
 * extensions. Today is Monday 2027-03-15.
 */
class TaskEvidenceTest extends TestCase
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

    /** @return array<int, array<string, mixed>> */
    private function evidence(Employee $employee, string $from = '2027-03-01', string $to = '2027-03-31'): array
    {
        return app(TaskPerformance::class)->evidence($employee->id, $from, $to);
    }

    /** @param  array<string, mixed>  $state */
    private function due(string $date, array $state = [], ?Employee $assignee = null): Task
    {
        return $this->dueTask($this->people['headA1'], $assignee ?? $this->people['staff'], $date, $state);
    }

    public function test_the_evidence_lists_counted_tasks_with_their_returns_and_extensions(): void
    {
        $late = $this->due('2027-03-01', ['status' => TaskStatus::Done, 'done_on' => '2027-03-03', 'done_at' => '2027-03-03 10:00:00']);
        $late->submissions()->forceCreate([
            'submitted_by' => $this->people['staff']->id, 'submitted_at' => '2027-03-01 09:00:00',
            'submitted_on' => '2027-03-01', 'outcome' => SubmissionOutcome::Returned, 'return_reason' => 'ناقص',
        ]);
        $late->extensions()->forceCreate([
            'requested_by' => $this->people['staff']->id, 'from_due_date' => '2027-02-28',
            'requested_due_date' => '2027-03-01', 'reason' => 'ضغط عمل', 'status' => ExtensionStatus::Approved,
            'decided_by' => $this->people['headA1']->id, 'decided_at' => '2027-02-27 10:00:00',
        ]);
        $open = $this->due('2027-03-02');

        $items = $this->evidence($this->people['staff'], '2027-03-01', '2027-03-14');

        $this->assertCount(2, $items);
        $this->assertSame([$late->id, $open->id], array_column($items, 'id'));
        $this->assertSame('late', $items[0]['outcome']);
        $this->assertSame(1, $items[0]['returns']);
        $this->assertSame(['2027-03-01', '2027-03-01', '2027-03-03'], [$items[0]['due_date'], $items[0]['counted_due'], $items[0]['done_on']]);
        $this->assertSame('2027-03-01', $items[0]['effective_due']['date']);
        $this->assertSame(
            ['from_due_date' => '2027-02-28', 'requested_due_date' => '2027-03-01', 'status' => 2, 'status_label' => ExtensionStatus::Approved->label()],
            array_intersect_key($items[0]['extensions'][0], array_flip(['from_due_date', 'requested_due_date', 'status', 'status_label'])),
        );
        $this->assertSame(['not_done', false, false], [$items[1]['outcome'], $items[1]['pending_review'], $items[1]['locked']]);
        $this->assertSame(TaskStatus::New->value, $items[1]['status']);
    }

    public function test_the_evidence_leaves_out_cancelled_and_upcoming_tasks(): void
    {
        $this->due('2027-03-01', ['status' => TaskStatus::Cancelled, 'cancelled_at' => '2027-03-02 10:00:00']);
        $this->due('2027-03-20');
        $done = $this->due('2027-03-02', ['status' => TaskStatus::Done, 'done_on' => '2027-03-02', 'done_at' => '2027-03-02 10:00:00']);

        $this->assertSame([$done->id], array_column($this->evidence($this->people['staff']), 'id'));
    }

    public function test_the_evidence_has_only_this_employees_tasks(): void
    {
        $this->due('2027-03-01', [], $this->people['staff2']);

        $this->assertSame([], $this->evidence($this->people['staff']));
    }
}
