<?php

declare(strict_types=1);

namespace Tests\Feature\Performance\Concerns;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Support\Quarter;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use Carbon\Carbon;
use Database\Seeders\SchedulingSeeder;

/**
 * A small company for the evaluation's tests. Today is Saturday 2027-04-03,
 * 09:00, and the quarter evaluated is the first of 2027: 90 days, 77 of them
 * the office's (Saturday to Thursday), everyone's default. Everyone was hired
 * 2020-01-01 and has an active account.
 *
 *   GA root (gm)
 *   ├── A   division (headA)  ── A1 section (headA1): staff, staff2
 *   ├── B   division, managed by headB, who is FILED IN BOD
 *   ├── HR  division (hrHead) ── HRP section (headPerf): clerk1, clerk2
 *   └── BOD division-level unit, with no manager
 */
trait PerformanceFixtures
{
    /** @var array<string, Department> */
    protected array $units = [];

    /** @var array<string, Employee> */
    protected array $people = [];

    protected function setUpPerformance(): void
    {
        $this->today('2027-04-03');
        $this->seed(SchedulingSeeder::class);

        $unit = static fn (string $code, int $level, ?Department $parent): Department => Department::create([
            'name' => "وحدة {$code}", 'code' => $code, 'level' => DepartmentLevel::cases()[$level]->value, 'parent_id' => $parent?->id,
        ]);
        $ga = $unit('GA', 0, null);
        $a = $unit('A', 1, $ga);
        $hr = $unit('HR', 1, $ga);
        $this->units = [
            'ga' => $ga, 'a' => $a, 'a1' => $unit('A1', 2, $a), 'b' => $unit('B', 1, $ga),
            'hr' => $hr, 'hrp' => $unit('HRP', 2, $hr), 'bod' => $unit('BOD', 1, $ga),
        ];

        $filed = [
            'gm' => 'ga', 'headA' => 'a', 'headA1' => 'a1', 'staff' => 'a1', 'staff2' => 'a1', 'headB' => 'bod',
            'hrHead' => 'hr', 'headPerf' => 'hrp', 'clerk1' => 'hrp', 'clerk2' => 'hrp',
        ];
        foreach ($filed as $key => $code) {
            $this->people[$key] = $this->person($this->units[$code]);
        }

        foreach (['ga' => 'gm', 'a' => 'headA', 'a1' => 'headA1', 'b' => 'headB', 'hr' => 'hrHead', 'hrp' => 'headPerf'] as $code => $manager) {
            $this->units[$code]->update(['manager_id' => $this->people[$manager]->id]);
        }
    }

    protected function tearDownPerformance(): void
    {
        Carbon::setTestNow();
    }

    /** The company date, at 09:00. */
    protected function today(string $date): void
    {
        Carbon::setTestNow(Carbon::parse("{$date} 09:00:00", config('attendance.timezone')));
    }

    /** @param  array<string, mixed>  $attributes */
    protected function person(?Department $unit, array $attributes = []): Employee
    {
        $employee = Employee::factory()->create($attributes + ['department_id' => $unit?->id, 'hire_date' => '2020-01-01']);
        User::factory()->create(['employee_id' => $employee->id]);

        return $employee;
    }

    protected function accountOf(Employee $employee): User
    {
        return User::where('employee_id', $employee->id)->sole();
    }

    /** The guards' cycle: three days on, three off, from `$cycleStart`; assigned on January 1st, as no schedule starts in the past. */
    protected function makeGuard(Employee $employee, string $cycleStart = '2027-01-01'): void
    {
        $this->today('2027-01-01');
        app(ScheduleAssigner::class)->assign($employee, WorkSchedule::where('code', 'GUARD')->sole(), '2027-01-01', $cycleStart, User::factory()->create());
        $this->today('2027-04-03');
    }

    /** @param  array<int, Department>  $units  none = the whole company */
    protected function cycle(array $units = [], int $year = 2027, int $quarter = 1): PerformanceCycle
    {
        $period = new Quarter($year, $quarter);
        $cycle = PerformanceCycle::create([
            'year' => $year, 'quarter' => $quarter, 'starts_on' => $period->startsOn(), 'ends_on' => $period->endsOn(),
        ]);
        $cycle->units()->sync(array_map(static fn (Department $unit): int => $unit->id, $units));

        return $cycle;
    }
}
