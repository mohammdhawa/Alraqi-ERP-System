<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks\Concerns;

use App\Modules\Auth\Models\Notification;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSeries;
use App\Modules\Tasks\Services\OccurrenceGenerator;
use App\Modules\Tasks\Services\TaskCreation;
use App\Modules\Tasks\Services\TaskPeople;
use Carbon\Carbon;
use Database\Seeders\SchedulingSeeder;
use Laravel\Sanctum\Sanctum;

/**
 * A small company for the tasks tests. Today is Monday 2027-03-15, 09:00; the
 * OFFICE schedule (Saturday to Thursday) is everyone's default.
 *
 *   gm (root, managed by gm)
 *   ├── a  (division, headA)
 *   │    └── a1 (section, headA1) — staff, staff2
 *   └── b  (division, headB) — staffB
 */
trait TaskFixtures
{
    /** @var array<string, Department> */
    protected array $units = [];

    /** @var array<string, Employee> */
    protected array $people = [];

    protected function setUpTasks(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-03-15 09:00:00', config('attendance.timezone')));
        $this->seed(SchedulingSeeder::class);

        $level = static fn (int $index): int => DepartmentLevel::cases()[$index]->value;
        $gm = Department::create(['name' => 'الإدارة العامة', 'code' => 'GM', 'level' => $level(0), 'parent_id' => null]);
        $a = Department::create(['name' => 'إدارة أ', 'code' => 'A', 'level' => $level(1), 'parent_id' => $gm->id]);
        $a1 = Department::create(['name' => 'قسم أ-1', 'code' => 'A1', 'level' => $level(2), 'parent_id' => $a->id]);
        $b = Department::create(['name' => 'إدارة ب', 'code' => 'B', 'level' => $level(1), 'parent_id' => $gm->id]);
        $this->units = compact('gm', 'a', 'a1', 'b');

        foreach (['gm' => $gm, 'headA' => $a, 'headA1' => $a1, 'headB' => $b, 'staff' => $a1, 'staff2' => $a1, 'staffB' => $b] as $key => $unit) {
            $this->people[$key] = $this->person($unit);
        }

        $gm->update(['manager_id' => $this->people['gm']->id]);
        $a->update(['manager_id' => $this->people['headA']->id]);
        $a1->update(['manager_id' => $this->people['headA1']->id]);
        $b->update(['manager_id' => $this->people['headB']->id]);
    }

    protected function tearDownTasks(): void
    {
        Carbon::setTestNow();
    }

    protected function person(Department $unit): Employee
    {
        $employee = Employee::factory()->create(['department_id' => $unit->id]);
        User::factory()->create(['employee_id' => $employee->id]);

        return $employee;
    }

    protected function accountOf(Employee $employee): User
    {
        return User::where('employee_id', $employee->id)->sole();
    }

    protected function actingAsPerson(Employee $employee): User
    {
        $user = $this->accountOf($employee);
        Sanctum::actingAs($user);

        return $user;
    }

    protected function people(): TaskPeople
    {
        return app(TaskPeople::class);
    }

    /**
     * @return array<int, string> the notification types this person received
     */
    protected function notificationsOf(Employee $employee): array
    {
        return Notification::where('user_id', $this->accountOf($employee)->id)->orderBy('id')->pluck('type')->all();
    }

    /**
     * A task as a manager creates it, through the service: the assigner's
     * account, a title, due Thursday 2027-03-18 unless given.
     *
     * @param  array<string, mixed>  $input
     */
    protected function task(Employee $assigner, Employee $assignee, array $input = []): Task
    {
        return app(TaskCreation::class)->create($this->accountOf($assigner), $input + [
            'title'       => 'مهمة',
            'assignee_id' => $assignee->id,
            'due_date'    => '2027-03-18',
        ]);
    }

    /**
     * A task due on any date, the past included — made as a manager makes
     * one, then dated and put in the given state directly.
     *
     * @param  array<string, mixed>  $state
     */
    protected function dueTask(Employee $assigner, Employee $assignee, string $due, array $state = []): Task
    {
        $task = $this->task($assigner, $assignee);
        $task->forceFill(['due_date' => $due, 'original_due_date' => $due] + $state)->save();

        return $task->refresh();
    }

    /**
     * A series as a manager sets it up: weekly on Thursday from 2027-03-15,
     * «تقرير أسبوعي», unless given. Inserted directly; nothing is generated.
     *
     * @param  array<string, mixed>  $input
     */
    protected function series(Employee $assigner, Employee $assignee, array $input = []): TaskSeries
    {
        return TaskSeries::create($input + [
            'title'            => 'تقرير أسبوعي',
            'assigned_by'      => $assigner->id,
            'assignee_id'      => $assignee->id,
            'department_id'    => $assignee->department_id,
            'collaborator_ids' => [],
            'frequency'        => TaskFrequency::Weekly,
            'weekday'          => 4,
            'starts_on'        => '2027-03-15',
        ]);
    }

    /**
     * The 08:00 generation on a company date, with the clock set to it.
     * Never named `run`: PHPUnit's `TestCase::run()` is final.
     *
     * @return array{generated: int, skipped: int, stopped: int}
     */
    protected function generateOn(string $date): array
    {
        Carbon::setTestNow(Carbon::parse($date.' 08:00:00', config('attendance.timezone')));

        return app(OccurrenceGenerator::class)->run($date);
    }
}
