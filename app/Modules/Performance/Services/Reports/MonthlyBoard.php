<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services\Reports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Services\QuarterDays;
use App\Modules\Tasks\Services\TaskPerformance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The monthly board (evaluation design §13, P16; plan R10): per employee for
 * one month, attendance as criterion 01 counts it and tasks as criterion 03
 * counts them, read live. NO SCORE, and nothing proposed: it is not an
 * evaluation.
 *
 * Everyone employed any day of the month is on it, each over their own days
 * (no absence before their hire or after their last day), placed by the unit
 * they are in today: a manager by the unit they manage. Attendance runs to
 * today; tasks over the whole month, so those still to come show as upcoming.
 */
class MonthlyBoard
{
    /** The earliest month shown. */
    public const FIRST_MONTH = '2026-01';

    public const NOT_STARTED = 'لا تُعرض لوحة شهر لم يبدأ.';

    private const ATTENDANCE = ['scheduled_days', 'leave_days', 'absences', 'late', 'early', 'missing_checkouts'];

    private const TASKS = ['counted', 'on_time', 'late', 'not_done', 'upcoming'];

    public function __construct(
        private readonly ReportReach $reach,
        private readonly QuarterDays $days,
        private readonly TaskPerformance $tasks,
        private readonly UnitManagers $managers,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /**
     * Those employed any day between the two. As a cycle reads employment: a
     * deletion proves no departure, so someone who left counts only with a
     * last day of work.
     *
     * @param  Builder<Employee>  $employees
     * @return Builder<Employee>
     */
    public static function employed(Builder $employees, string $from, string $to): Builder
    {
        return $employees
            ->where(static fn (Builder $hired) => $hired->whereNull('hire_date')->orWhereDate('hire_date', '<=', $to))
            ->where(static fn (Builder $kept) => $kept->whereDate('termination_date', '>=', $from)
                ->orWhere(static fn (Builder $still) => $still->whereNull('termination_date')->whereNull('deleted_at')
                    ->where('status', '!=', EmployeeStatus::Terminated)));
    }

    /**
     * @param  string  $month  YYYY-MM
     * @param  array<string, mixed>  $filters  `department_id` (where each is placed today, and its subtree), `employee_id`
     * @return array{month: string, counted_to: string, people: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function for(User $user, string $month, array $filters = []): array
    {
        $this->reach->assertAny($user);

        $first = CarbonImmutable::parse("{$month}-01")->toDateString();
        $last = CarbonImmutable::parse($first)->endOfMonth()->toDateString();
        $today = $this->calendar->today();
        if ($first > $today) {
            throw ValidationException::withMessages(['month' => self::NOT_STARTED]);
        }
        $countedTo = min($last, $today);

        $tree = Department::query()->get()->keyBy('id');
        $managing = $this->managers->unitsOfAll($tree);
        $placed = static fn (Employee $employee): ?int => $managing[$employee->id] ?? $employee->department_id;
        $within = isset($filters['department_id']) ? array_fill_keys(Department::subtreeIds([(int) $filters['department_id']]), true) : null;

        $employees = self::employed($this->reach->employees($user), $first, $countedTo)
            ->matchingPeople(array_intersect_key($filters, ['employee_id' => true]))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get()
            ->filter(static fn (Employee $employee): bool => $within === null || isset($within[$placed($employee)]))
            ->values();

        // Their own days: from the hire, to the last day, and attendance to today.
        $month = $attendance = [];
        foreach ($employees as $employee) {
            $from = max($first, $employee->hire_date?->toDateString() ?? $first);
            $to = min($last, $employee->termination_date?->toDateString() ?? $last);
            $month[$employee->id] = [$from, $to];
            $attendance[$employee->id] = [$from, min($to, $countedTo)];
        }

        $days = $this->days->between($employees, $attendance);
        $tasks = [];
        foreach (collect($month)->groupBy(static fn (array $span): string => implode(' ', $span), true) as $span => $sharing) {
            $tasks += $this->tasks->summarise($sharing->keys()->all(), ...explode(' ', (string) $span));
        }

        $people = [];
        foreach ($employees as $employee) {
            $unit = $tree[$placed($employee)] ?? null;
            $figures = $days[$employee->id]['figures'];
            $people[] = [
                'employee'   => EmployeeStub::from($employee),
                'unit'       => $unit === null ? null : ['id' => (int) $unit->id, 'name' => $unit->name],
                'from'       => $attendance[$employee->id][0],
                'to'         => $attendance[$employee->id][1],
                'attendance' => [
                    'scheduled_days'    => $days[$employee->id]['scheduled'],
                    'leave_days'        => $days[$employee->id]['leave'],
                    'absences'          => $figures->absences,
                    'late'              => $figures->late,
                    'early'             => $figures->early,
                    'missing_checkouts' => $figures->missingCheckouts,
                ],
                'tasks'      => array_intersect_key($tasks[$employee->id], array_flip(self::TASKS)),
            ];
        }

        $totals = ['people' => count($people)] + array_fill_keys([...self::ATTENDANCE, ...array_map(static fn (string $key): string => "tasks_{$key}", self::TASKS)], 0);
        foreach ($people as $row) {
            foreach (self::ATTENDANCE as $key) {
                $totals[$key] += $row['attendance'][$key];
            }
            foreach (self::TASKS as $key) {
                $totals["tasks_{$key}"] += $row['tasks'][$key];
            }
        }

        return ['month' => substr($first, 0, 7), 'counted_to' => $countedTo, 'people' => $people, 'totals' => $totals];
    }
}
