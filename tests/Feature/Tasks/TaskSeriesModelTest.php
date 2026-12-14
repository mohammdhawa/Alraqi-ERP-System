<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Resources\AuditLogDetailResource;
use App\Modules\Auth\Resources\AuditTargetStub;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSeries;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The series table and model (tasks design §5.7, §5.1 `series_id`).
 */
class TaskSeriesModelTest extends TestCase
{
    use RefreshDatabase;

    private function rawSeries(): TaskSeries
    {
        $assignee = Employee::factory()->create();

        return TaskSeries::create([
            'title'            => 'تقرير أسبوعي',
            'assigned_by'      => Employee::factory()->create()->id,
            'assignee_id'      => $assignee->id,
            'department_id'    => $assignee->department_id,
            'collaborator_ids' => [7],
            'frequency'        => TaskFrequency::Weekly,
            'weekday'          => 4,
            'starts_on'        => '2027-03-15',
        ]);
    }

    private function occurrence(?TaskSeries $series, string $due): Task
    {
        $assignee = Employee::factory()->create();

        return Task::create([
            'title'             => 'مهمة',
            'status'            => TaskStatus::New,
            'assigned_by'       => Employee::factory()->create()->id,
            'assignee_id'       => $assignee->id,
            'due_date'          => $due,
            'original_due_date' => $due,
            'series_id'         => $series?->id,
        ]);
    }

    public function test_a_series_keeps_its_schedule_and_its_occurrences(): void
    {
        $series = $this->rawSeries()->fresh();

        $this->assertSame(TaskFrequency::Weekly, $series->frequency);
        $this->assertSame('أسبوعية', $series->frequency->label());
        $this->assertSame([7], $series->collaborator_ids);
        $this->assertInstanceOf(CarbonInterface::class, $series->starts_on);
        $this->assertSame(2, (int) $series->priority->value);
        $this->assertFalse($series->isStopped());

        $task = $this->occurrence($series, '2027-03-18');
        $this->assertSame([$task->id], $series->occurrences()->pluck('id')->all());
        $this->assertSame($series->id, $task->series->id);
    }

    public function test_one_occurrence_per_series_and_due_date(): void
    {
        $this->occurrence(null, '2027-03-18');
        $this->occurrence(null, '2027-03-18');
        $series = $this->rawSeries();
        $this->occurrence($series, '2027-03-18');

        $this->expectException(QueryException::class);
        $this->occurrence($series, '2027-03-18');
    }

    public function test_the_series_alias_is_morph_mapped_labelled_and_gated(): void
    {
        $this->assertSame(TaskSeries::class, Relation::getMorphedModel('task_series'));
        $this->assertSame(['auth.audit.view'], AuditLogDetailResource::TYPE_VIEW_PERMISSIONS['task_series'] ?? null);
        $this->assertSame('مهمة متكررة', AuditTargetStub::TYPE_LABELS['task_series'] ?? null);
    }
}
