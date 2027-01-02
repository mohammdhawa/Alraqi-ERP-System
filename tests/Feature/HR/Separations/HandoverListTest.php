<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Enums\StepStatus;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Services\HandoverList;
use App\Modules\Leave\Enums\LeaveStatus;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskCollaborator;
use App\Modules\Tasks\Models\TaskSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Custody\CustodyFixtures;
use Tests\TestCase;

/** What someone who leaves still has open (end-of-service design §7). */
class HandoverListTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    private Employee $employee;

    private ?PerformanceCycle $cycle = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->at('2027-01-10 09:00');
        $this->began = null;
        $this->employee = $this->leaver();
    }

    private function list(?string $lastDay = null): array
    {
        return app(HandoverList::class)->for($this->employee, $lastDay ?? $this->day(20), $this->day());
    }

    private function task(string $title, Employee $assignee, array $with = []): Task
    {
        return Task::create(['title' => $title, 'assigned_by' => $this->approver()->id, 'assignee_id' => $assignee->id,
            'due_date' => $this->day(5), 'original_due_date' => $this->day(5), ...$with]);
    }

    private function series(Employee $assignee, array $with = []): TaskSeries
    {
        return TaskSeries::create(['title' => 'تقرير', 'assigned_by' => $this->approver()->id, 'assignee_id' => $assignee->id,
            'collaborator_ids' => [], 'frequency' => TaskFrequency::Weekly, 'weekday' => 1, 'starts_on' => $this->day(-30), ...$with]);
    }

    private function evaluation(Employee $evaluator, array $with = []): PerformanceEvaluation
    {
        $this->cycle ??= PerformanceCycle::create(['year' => 2026, 'quarter' => 4, 'starts_on' => '2026-10-01', 'ends_on' => '2026-12-31']);

        return PerformanceEvaluation::create([
            'cycle_id' => $this->cycle->id, 'employee_id' => $this->leaver()->id, 'evaluator_id' => $evaluator->id,
            'template_version_id' => PerformanceTemplateVersion::query()->value('id'), 'status' => EvaluationStatus::Entry,
            'employed_from' => '2026-10-01', 'employed_to' => '2026-12-31', 'scheduled_days' => 60, 'leave_days' => 0, 'work_share' => 100, ...$with,
        ]);
    }

    public function test_someone_with_nothing_open(): void
    {
        $this->assertSame([
            'tasks'        => ['count' => 0, 'titles' => []],
            'series'       => 0,
            'approvals'    => 0,
            'documents'    => 0,
            'evaluations'  => 0,
            'own_requests' => ['leaves' => 0, 'swaps' => 0, 'requests' => 0],
            'leave_after'  => [],
            'leave_left'   => 15,
            'custody'      => ['count' => 0, 'items' => []],
            'to_settle'    => 0,
        ], $this->list());
    }

    public function test_someone_with_one_of_each(): void
    {
        $this->task('لاحقة', $this->employee, ['due_date' => $this->day(9), 'status' => TaskStatus::Submitted]);
        $this->task('قريبة', $this->employee, ['due_date' => $this->day(2)]);
        $this->series($this->employee);
        $this->undecidedLeave($this->leaver(), $this->employee);
        $this->waitsFor($this->leaveOf($this->leaver(), $this->day(3), $this->day(4), LeaveStatus::Pending), $this->approver(), $this->employee);
        $document = $this->sentTo($this->leaver(), EmployeeDocumentType::Contract, DocumentStatus::cases()[0]);
        $this->waitsFor($document, $this->employee);
        $this->evaluation($this->employee);
        $this->undecidedLeave($this->employee);
        $this->undecidedSwap($this->employee);
        $this->undecidedRequest($this->employee);
        ApprovalStep::query()->whereKey($this->undecidedRequest($this->leaver())->approval->steps->last()->id)->update(['approver_id' => $this->employee->id]);
        $this->leaveOf($this->employee, $this->day(18), $this->day(23), LeaveStatus::Approved, ['requested_days' => 4]);
        $this->signed($this->employee, item: $this->item(['name' => 'Dell 5420']));
        $this->handed($this->employee, ['status' => HandoverStatus::Objected], $this->item(['name' => 'Kia Rio']));

        $this->assertSame([
            'tasks'        => ['count' => 2, 'titles' => ['قريبة', 'لاحقة']],
            'series'       => 1,
            'approvals'    => 3,   // at any order: each has to be reassigned
            'documents'    => 1,
            'evaluations'  => 1,
            'own_requests' => ['leaves' => 1, 'swaps' => 1, 'requests' => 1],
            'leave_after'  => [['from' => $this->day(21), 'to' => $this->day(23)]],
            'leave_left'   => 11,
            'custody'      => ['count' => 2, 'items' => [['name' => 'Dell 5420', 'signed' => true], ['name' => 'Kia Rio', 'signed' => false]]],
            'to_settle'    => 9,
        ], $this->list());
    }

    public function test_what_does_not_count(): void
    {
        $other = $this->leaver();
        foreach ([HandoverStatus::Returned, HandoverStatus::Lost, HandoverStatus::Cancelled] as $over) {
            $this->handed($this->employee, ['status' => $over]);
        }
        $this->signed($other);
        $this->task('أُنجزت', $this->employee, ['status' => TaskStatus::Done]);
        $this->task('أُلغيت', $this->employee, ['status' => TaskStatus::Cancelled]);
        $this->task('أسندها', $other, ['assigned_by' => $this->employee->id]);
        TaskCollaborator::create(['task_id' => $this->task('يشارك فيها', $other)->id, 'employee_id' => $this->employee->id, 'added_by' => $other->id]);
        $this->series($this->employee, ['stopped_at' => now()]);
        $this->series($this->employee, ['ends_on' => $this->day(-1)]);
        $this->series($other, ['assigned_by' => $this->employee->id]);

        $this->undecidedLeave($other, $this->employee);
        ApprovalStep::query()->where('approver_id', $this->employee->id)->update(['status' => StepStatus::Approved]);
        $closed = $this->undecidedLeave($other, $this->employee, ['start_date' => $this->day(8), 'end_date' => $this->day(9)]);
        DB::table('approvals')->where('approvable_id', $closed->id)->update(['status' => 4]);

        $this->evaluation($this->employee, ['manager_submitted_at' => now()]);
        $this->evaluation($this->employee, ['status' => EvaluationStatus::Review]);
        $this->leaveOf($this->employee, $this->day(19), $this->day(20), LeaveStatus::Approved, ['requested_days' => 0]);
        $this->leaveOf($this->employee, $this->day(25), $this->day(26), LeaveStatus::Rejected);
        $this->undecidedSwap($other, $this->employee);

        $this->assertSame([0, 0, 0, 0, 0, ['leaves' => 0, 'swaps' => 0, 'requests' => 0], [], 0], [
            $this->list()['tasks']['count'], $this->list()['series'], $this->list()['approvals'], $this->list()['documents'],
            $this->list()['evaluations'], $this->list()['own_requests'], $this->list()['leave_after'], $this->list()['to_settle'],
        ]);
    }

    public function test_the_titles_are_not_without_end(): void
    {
        foreach (range(1, 53) as $n) {
            $this->task("مهمة {$n}", $this->employee);
        }

        $tasks = $this->list()['tasks'];
        $this->assertSame([53, 50], [$tasks['count'], count($tasks['titles'])]);
    }

    public function test_the_page_asks_a_fixed_number_of_queries(): void
    {
        $this->task('واحدة', $this->employee);
        $this->evaluation($this->employee);
        $people = [$this->employee, ...array_map(fn (): Employee => $this->leaver(), range(1, 11))];
        $this->undecidedLeave($this->leaver(), $people[4]);
        $counts = [];

        foreach ([2, 12] as $many) {
            DB::enableQueryLog();
            $rows = app(HandoverList::class)->countsFor(array_map(static fn (Employee $one): int => $one->id, array_slice($people, 0, $many)));
            $counts[] = count(DB::getQueryLog());
            DB::flushQueryLog();
        }

        $this->assertSame($counts[0], $counts[1]);
        $this->assertSame(['tasks' => 1, 'approvals' => 0, 'documents' => 0, 'evaluations' => 1, 'custody' => 0, 'to_settle' => 2], $rows[$this->employee->id]);
        $this->assertSame(['tasks' => 0, 'approvals' => 1, 'documents' => 0, 'evaluations' => 0, 'custody' => 0, 'to_settle' => 1], $rows[$people[4]->id]);
        $this->assertSame(0, $rows[$people[11]->id]['to_settle']);
    }
}
