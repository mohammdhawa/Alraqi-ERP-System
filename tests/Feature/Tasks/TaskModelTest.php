<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Resources\AuditLogDetailResource;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\TaskEventType;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The tasks tables and models (tasks design §5.1–5.6).
 */
class TaskModelTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rawTask(array $overrides = []): Task
    {
        $assignee = Employee::factory()->create();

        return Task::create($overrides + [
            'title'             => 'مهمة',
            'priority'          => 2,
            'status'            => TaskStatus::New,
            'assigned_by'       => Employee::factory()->create()->id,
            'assignee_id'       => $assignee->id,
            'department_id'     => $assignee->department_id,
            'due_date'          => '2027-03-18',
            'original_due_date' => $overrides['due_date'] ?? '2027-03-18',
        ])->fresh();
    }

    public function test_a_task_casts_its_dates_and_enums(): void
    {
        $task = $this->rawTask(['due_date' => '2027-03-18', 'priority' => 3]);

        $this->assertSame('2027-03-18', $task->due_date->toDateString());
        $this->assertSame(TaskStatus::New, $task->status);
        $this->assertSame('عالية', $task->priority->label());
        $this->assertFalse($task->requires_attachment);
        $this->assertTrue($task->isOpen());
        $this->assertFalse($task->isLocked());
    }

    public function test_record_writes_an_event_with_its_actor_and_data(): void
    {
        $user = User::factory()->create();
        $event = $this->rawTask()->record(TaskEventType::Edited, $user, ['changes' => ['title' => ['أ', 'ب']]]);

        $this->assertSame($user->id, $event->actor_id);
        $this->assertSame(['changes' => ['title' => ['أ', 'ب']]], $event->fresh()->data);
        $this->assertSame('عُدّلت', $event->type->label());
        $this->assertNotNull($event->created_at);
    }

    public function test_a_collaborator_is_listed_once(): void
    {
        $task = $this->rawTask();
        $id = Employee::factory()->create()->id;
        $task->collaborators()->create(['employee_id' => $id, 'added_by' => $task->assigned_by]);

        $this->expectException(QueryException::class);
        $task->collaborators()->create(['employee_id' => $id, 'added_by' => $task->assigned_by]);
    }

    public function test_the_task_aliases_are_morph_mapped_labelled_and_gated(): void
    {
        foreach (['task', 'task_submission', 'task_comment'] as $alias) {
            $this->assertNotNull(Relation::getMorphedModel($alias), $alias);
            $this->assertSame(['auth.audit.view'], AuditLogDetailResource::TYPE_VIEW_PERMISSIONS[$alias] ?? null, $alias);
        }
    }

    /** Without a default of its own, MariaDB makes the column ON UPDATE: a decision would rewrite when the task was handed in. */
    public function test_the_time_of_a_submission_has_a_default_of_its_own(): void
    {
        $column = collect(Schema::getColumns('task_submissions'))->firstWhere('name', 'submitted_at');

        $this->assertFalse($column['nullable']);
        $this->assertStringContainsStringIgnoringCase('current_timestamp', (string) $column['default']);
    }
}
