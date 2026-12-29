<?php

declare(strict_types=1);

namespace Tests\Feature\Performance\Concerns;

use App\Modules\Attendance\Contracts\ExpectedShifts;
use App\Modules\Attendance\Enums\AttendanceEventType;
use App\Modules\Attendance\Enums\AttendanceRecordStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Support\Duty;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\Permission;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\CycleStart;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use Carbon\CarbonImmutable;

/** What an evaluation is entered from: a started cycle, the quarter's attendance, and its tasks. */
trait EntryFixtures
{
    use PerformanceFixtures;

    protected function started(?PerformanceCycle $cycle = null): PerformanceCycle
    {
        return app(CycleStart::class)->start($cycle ?? $this->cycle());
    }

    protected function evaluationOf(string $person, ?PerformanceCycle $cycle = null): PerformanceEvaluation
    {
        return PerformanceEvaluation::query()
            ->where('employee_id', $this->people[$person]->id)
            ->when($cycle !== null, fn ($query) => $query->where('cycle_id', $cycle->id))
            ->sole();
    }

    /** Give this person's account HR's entry permission: the whole company, or one unit and what is under it. */
    protected function scorer(string $person, ?Department $unit = null): User
    {
        return $this->grant($this->accountOf($this->people[$person]), 'performance.evaluations.score', $unit);
    }

    protected function grant(User $account, string $permission, ?Department $unit = null): User
    {
        $this->seedRbac();
        $role = Role::firstOrCreate(['name' => "test-{$permission}"]);
        $role->permissions()->sync(Permission::where('name', $permission)->pluck('id'));
        $account->roles()->attach($role->id, $unit === null ? [] : ['scope_type' => ScopeType::Unit->value, 'scope_department_id' => $unit->id]);
        PermissionCache::flush();

        return $account->refresh();
    }

    /**
     * Attend every duty that starts in the span, on time, but those starting
     * on the dates in `$except`.
     *
     * @param  array<int, string>  $except
     */
    protected function attend(Employee $who, array $except = [], string $from = '2027-01-01', string $to = '2027-03-31'): void
    {
        foreach ($this->duties($who, $from, $to) as $duty) {
            if (! in_array($duty->shiftDate(), $except, true)) {
                $this->attendDuty($who, $duty->shiftDate());
            }
        }
    }

    /** One duty, its start and end moved by minutes: late 20 arrives 20 minutes after the start, early 20 leaves 20 before the end. */
    protected function attendDuty(Employee $who, string $date, int $late = 0, int $early = 0, bool $checkout = true, bool $missing = false): AttendanceRecord
    {
        $duty = collect($this->duties($who, $date, $date))->sole(fn (Duty $duty): bool => $duty->shiftDate() === $date);

        $in = AttendanceRecord::factory()->checkIn()->create([
            'employee_id' => $who->id,
            'recorded_at' => $duty->startsAt()->addMinutes($late)->format('Y-m-d H:i:s'),
            'shift_date'  => $date,
            'status'      => $missing ? AttendanceRecordStatus::MissingCheckout : null,
        ]);
        if ($checkout && ! $missing) {
            AttendanceRecord::factory()->create([
                'type'        => AttendanceEventType::CheckOut,
                'employee_id' => $who->id,
                'recorded_at' => $duty->endsAt()->subMinutes($early)->format('Y-m-d H:i:s'),
                'shift_date'  => $date,
                'work_hours'  => 7,
            ]);
        }

        return $in;
    }

    /** @return array<int, Duty> those starting in the span */
    private function duties(Employee $who, string $from, string $to): array
    {
        // From a duty's length before, so a run is cut where it really starts.
        $reach = CarbonImmutable::parse($from)->subDays(6)->toDateString();
        $until = CarbonImmutable::parse($to)->addDays(Duty::MAX_SHIFTS)->toDateString();
        $shifts = app(ExpectedShifts::class)->shiftsFor([$who->id], $reach, $until)[$who->id] ?? [];

        return array_values(array_filter(Duty::runs(array_values($shifts)), static fn (Duty $duty): bool => $duty->shiftDate() >= $from && $duty->shiftDate() <= $to));
    }

    /** A task of this person's due on a working day of the quarter, in the state its arguments say. */
    protected function dueTask(Employee $assignee, string $due, ?string $doneOn = null, TaskStatus $status = TaskStatus::InProgress): Task
    {
        return Task::create([
            'title'             => 'مهمة',
            'status'            => $doneOn !== null ? TaskStatus::Done : $status,
            'assigned_by'       => $this->people['headA1']->id,
            'assignee_id'       => $assignee->id,
            'department_id'     => $assignee->department_id,
            'due_date'          => $due,
            'original_due_date' => $due,
            'done_on'           => $doneOn,
            'done_at'           => $doneOn === null ? null : "{$doneOn} 10:00:00",
        ]);
    }

    /** `$count` tasks done on their date, from 2027-01-02 on, Fridays left out. */
    protected function tasksOnTime(Employee $assignee, int $count): void
    {
        for ($day = CarbonImmutable::parse('2027-01-02'); $count > 0; $day = $day->addDay()) {
            if (! $day->isFriday()) {
                $this->dueTask($assignee, $day->toDateString(), doneOn: $day->toDateString());
                $count--;
            }
        }
    }
}
