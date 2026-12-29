<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services\Reports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the reports and the monthly board may be narrowed to (evaluation
 * design §13): only what this reader reaches, by the rule that answers them.
 * Whoever may read but reaches nobody yet is offered nothing, not refused.
 */
class ReportChoices
{
    public function __construct(
        private readonly ReportReach $reach,
        private readonly ReachedUnits $units,
        private readonly UnitManagers $managers,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /**
     * @return array{
     *     quarters: list<array{year: int, quarter: int, label: string, closed: bool}>,
     *     units: list<array{id: int, name: string, parent_id: ?int, dissolved: bool}>,
     *     people: list<array{id: int, full_name: string, employee_number: string}>
     * }
     */
    public function reports(User $user): array
    {
        $this->reach->assertAny($user);

        // `concluded()` is what `ResultRows` reads as issued or not issued.
        $closed = array_fill_keys(self::distinct($this->reach->evaluations($user)->concluded(), 'cycle_id'), true);

        return [
            'quarters' => PerformanceCycle::query()->whereKey(self::distinct($this->reach->evaluations($user), 'cycle_id'))
                ->orderByDesc('year')->orderByDesc('quarter')->get()
                ->map(static fn (PerformanceCycle $cycle): array => [
                    'year'    => $cycle->year,
                    'quarter' => $cycle->quarter,
                    'label'   => $cycle->period()->label(),
                    'closed'  => isset($closed[$cycle->id]),
                ])->values()->all(),
            'units'  => $this->tree($user, self::distinct($this->reach->evaluations($user), 'department_id')),
            'people' => Employee::withTrashed()->whereIn('id', $this->reach->evaluations($user)->select('employee_id'))
                ->orderBy('first_name')->orderBy('last_name')->orderBy('id')->get()
                ->map(static fn (Employee $employee): array => EmployeeStub::from($employee))->values()->all(),
        ];
    }

    /**
     * By where each is placed today, as the board places them: those on any
     * month it shows.
     *
     * @return array{units: list<array{id: int, name: string, parent_id: ?int, dissolved: bool}>}
     */
    public function monthly(User $user): array
    {
        $this->reach->assertAny($user);

        $managing = $this->managers->unitsOfAll(Department::query()->get()->keyBy('id'));
        $placed = MonthlyBoard::employed($this->reach->employees($user), MonthlyBoard::FIRST_MONTH.'-01', $this->calendar->today())->toBase()->pluck('department_id', 'id')
            ->map(static fn (mixed $filed, int $employeeId): int => $managing[$employeeId] ?? (int) $filed);

        return ['units' => $this->tree($user, $placed->unique()->values()->all())];
    }

    /**
     * @param  list<int>  $unitIds
     * @return list<array{id: int, name: string, parent_id: ?int, dissolved: bool}>
     */
    private function tree(User $user, array $unitIds): array
    {
        /** @var Collection<int, Department> $tree */
        $tree = Department::withTrashed()->get()->keyBy('id');

        return array_map(static fn (int $unitId): array => ReachedUnits::described($tree[$unitId]), $this->units->listed($tree, $unitIds, $user->employee));
    }

    /**
     * @param  Builder<PerformanceEvaluation>  $evaluations
     * @return list<int>
     */
    private static function distinct(Builder $evaluations, string $column): array
    {
        return $evaluations->toBase()->whereNotNull($column)->distinct()->pluck($column)
            ->map(static fn (mixed $id): int => (int) $id)->all();
    }
}
