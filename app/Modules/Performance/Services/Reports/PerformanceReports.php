<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services\Reports;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Services\ManagersToday;
use App\Modules\Performance\Support\AnnualResult;
use App\Modules\Performance\Support\ReportPeriod;
use App\Modules\Performance\Support\ResultRow;
use App\Modules\Performance\Support\ResultSummary;
use App\Modules\Tasks\Services\TaskPerformance;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The evaluation's reports (evaluation design §13; plan R1–R12), each a small
 * aggregation over `ResultRows`: results only from approved versions, a
 * pending evaluation counted and never shown, the reader never in a row or a
 * total. On screen only: nothing is exported.
 */
class PerformanceReports
{
    public const REPORTS = ['individual', 'periods', 'units', 'company', 'top', 'attendance', 'tasks', 'training'];

    public const CANNOT_EMPLOYEE = 'لا يمكنك الاطلاع على تقارير هذا الموظف.';

    /** The attendance a result was read from (R7). */
    private const ATTENDANCE = ['scheduled_days', 'leave_days', 'absences', 'late', 'early', 'missing_checkouts'];

    /** The tasks a result was read from (R7). */
    private const TASKS = ['counted', 'on_time', 'late', 'not_done'];

    public function __construct(
        private readonly ResultRows $rows,
        private readonly ReportReach $reach,
        private readonly UnitManagers $managers,
    ) {}

    /**
     * @param  array<string, mixed>  $input  as `ReportRequest` validated it
     * @return array<string, mixed>
     */
    public function run(string $report, User $user, array $input): array
    {
        $this->reach->assertAny($user);
        $filters = array_filter(['employee_id' => $input['employee_id'] ?? null, 'department_id' => $input['department_id'] ?? null], static fn (mixed $value): bool => $value !== null);

        if ($report === 'periods') {
            return ['report' => $report, 'period' => ['from_year' => (int) $input['from_year'], 'to_year' => (int) $input['to_year']]]
                + $this->periods($user, (int) $input['from_year'], (int) $input['to_year'], $filters);
        }

        $period = new ReportPeriod((int) $input['year'], isset($input['quarter']) ? (int) $input['quarter'] : null);

        return ['report' => $report, 'period' => $period->toArray()] + match ($report) {
            'individual' => $this->individual($user, $period, (int) $input['employee_id']),
            'units'      => $this->units($user, $period, $filters),
            'company'    => $this->company($user, $period, $filters),
            'top'        => $this->top($user, $period, $filters),
            'attendance' => $this->figures($user, $period, $filters, 'attendance', self::ATTENDANCE),
            'tasks'      => $this->figures($user, $period, $filters, 'tasks', self::TASKS),
            'training'   => $this->training($user, $period, $filters),
        };
    }

    /**
     * One employee's quarters, criterion by criterion, with attendance and
     * tasks as their results kept them; the annual result for a whole year.
     *
     * @return array<string, mixed>
     */
    private function individual(User $user, ReportPeriod $period, int $employeeId): array
    {
        $employee = $this->reachable($user, $employeeId);
        $shown = $this->rows->for($user, $period, ['employee_id' => $employeeId])->reject(static fn (ResultRow $row): bool => $row->state === ResultRow::PENDING);

        return [
            'employee' => EmployeeStub::from($employee),
            'quarters' => $shown->map(static fn (ResultRow $row): array => self::quarter($row))->values()->all(),
            'annual'   => $period->quarter === null ? AnnualResult::of(self::results($shown)) : null,
        ];
    }

    /**
     * One employee or one unit across years: each quarter's average, and each
     * year's average of the annual results.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function periods(User $user, int $from, int $to, array $filters): array
    {
        $employee = isset($filters['employee_id']) ? $this->reachable($user, (int) $filters['employee_id']) : null;
        $quarters = $years = [];

        for ($year = $from; $year <= $to; $year++) {
            $rows = $this->rows->for($user, new ReportPeriod($year), $filters);

            foreach ($rows->groupBy(static fn (ResultRow $row): int => $row->quarter->number) as $ofQuarter) {
                $closed = $ofQuarter->where('state', '!=', ResultRow::PENDING);
                if ($closed->isEmpty()) {
                    continue;
                }
                $quarters[] = [
                    'year'       => $year,
                    'quarter'    => $ofQuarter->first()->quarter->number,
                    'label'      => $ofQuarter->first()->quarter->label(),
                    'issued'     => $closed->where('state', ResultRow::ISSUED)->count(),
                    'not_issued' => $closed->where('state', ResultRow::NOT_ISSUED)->count(),
                    'average'    => AnnualResult::average(self::results($closed)),
                ];
            }

            $annual = ResultSummary::annual($rows->where('state', ResultRow::ISSUED));
            if ($annual !== []) {
                $years[] = ['year' => $year, 'people' => count($annual), 'average' => AnnualResult::average($annual)];
            }
        }

        return [
            'employee' => EmployeeStub::from($employee),
            'unit'     => isset($filters['department_id']) ? self::named(Department::withTrashed()->find($filters['department_id'])) : null,
            'quarters' => $quarters,
            'years'    => $years,
        ];
    }

    /**
     * Each unit with someone reached in it or under it (R9): its own people
     * and its subtree side by side, by the units at closing, dissolved ones
     * by their name. The tree is drawn from where the reached people meet,
     * or from the unit the reader manages if that is above.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function units(User $user, ReportPeriod $period, array $filters): array
    {
        $rows = $this->rows->for($user, $period, $filters)->filter(static fn (ResultRow $row): bool => $row->unit !== null);
        $tree = Department::withTrashed()->get()->keyBy('id');
        $paths = $rows->mapWithKeys(static fn (ResultRow $row): array => [$row->evaluationId => array_map(static fn (Department $unit): int => $unit->id, ManagersToday::pathUp($tree, $row->unit->id))]);

        if ($paths->isEmpty()) {
            return ['units' => []];
        }

        $top = self::meeting($paths->values()->all());
        $managed = $user->employee === null ? null : $this->managers->unitOf($user->employee);
        $above = array_map(static fn (Department $unit): int => $unit->id, ManagersToday::pathUp($tree, $top));
        if ($managed !== null && in_array($managed->id, $above, true) && $managed->code !== config('performance.board_unit_code')) {
            $top = $managed->id;
        }

        $listed = [];
        foreach ($paths as $path) {
            foreach ($path as $unitId) {
                $listed[$unitId] = count(ManagersToday::pathUp($tree, $unitId));
                if ($unitId === $top) {
                    break;
                }
            }
        }
        uksort($listed, static fn (int $a, int $b): int => [$listed[$a], $tree[$a]->name, $a] <=> [$listed[$b], $tree[$b]->name, $b]);

        $year = $period->quarter === null;

        return ['units' => array_map(static fn (int $unitId): array => [
            'unit'    => ['id' => $unitId, 'name' => $tree[$unitId]->name, 'parent_id' => $tree[$unitId]->parent_id === null ? null : (int) $tree[$unitId]->parent_id, 'dissolved' => $tree[$unitId]->trashed()],
            'own'     => ResultSummary::of($rows->filter(static fn (ResultRow $row): bool => $row->unit->id === $unitId), $year),
            'subtree' => ResultSummary::of($rows->filter(static fn (ResultRow $row): bool => in_array($unitId, $paths[$row->evaluationId], true)), $year),
        ], array_keys($listed))];
    }

    /**
     * Everyone reached, totalled; the reasons nothing was issued; and each
     * إدارة at closing.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function company(User $user, ReportPeriod $period, array $filters): array
    {
        $rows = $this->rows->for($user, $period, $filters);
        $year = $period->quarter === null;
        $totals = ResultSummary::of($rows, $year);

        $divisions = $rows->groupBy(static fn (ResultRow $row): int => $row->division->id ?? 0)
            ->map(static fn (Collection $own): array => ['division' => self::named($own->first()->division)] + ResultSummary::of($own, $year))
            ->sortBy(static fn (array $division): array => [$division['division'] === null, $division['division']['name'] ?? ''])
            ->values()->all();

        return [
            'totals'    => $totals,
            'reasons'   => array_values(array_map(
                static fn (int $reason): array => ['value' => $reason, 'label' => NotIssuedReason::from($reason)->label(), 'count' => $totals['not_issued'][$reason]],
                array_keys(array_filter($totals['not_issued'])),
            )),
            'divisions' => $divisions,
        ];
    }

    /**
     * Those in band ممتاز (R8): for the quarter, or by their annual result for
     * a year; best first.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function top(User $user, ReportPeriod $period, array $filters): array
    {
        $issued = $this->rows->for($user, $period, $filters)->where('state', ResultRow::ISSUED);

        $people = $period->quarter !== null
            ? $issued->filter(static fn (ResultRow $row): bool => $row->band === Band::Excellent)->map(static fn (ResultRow $row): array => [
                'employee' => EmployeeStub::from($row->employee), 'unit' => self::named($row->unit), 'result' => self::decimal($row->result),
                'band' => $row->band->value, 'band_label' => $row->band->label(),
            ])
            : $issued->groupBy(static fn (ResultRow $row): int => $row->employee->id)->map(static function (Collection $own): ?array {
                $annual = AnnualResult::of($own->map(static fn (ResultRow $row): float => (float) $row->result)->values()->all());

                return $annual === null || $annual['band'] !== Band::Excellent->value ? null
                    : ['employee' => EmployeeStub::from($own->last()->employee), 'unit' => self::named($own->last()->unit)] + $annual;
            })->filter();

        return ['people' => $people
            ->sortBy(static fn (array $person): array => [-(float) $person['result'], $person['employee']['full_name'] ?? '', $person['employee']['id']])
            ->values()->all()];
    }

    /**
     * Attendance or tasks as the results kept them (R7): per person, summed
     * over a year's quarters; per unit at closing; and in total.
     *
     * @param  'attendance'|'tasks'  $kind
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function figures(User $user, ReportPeriod $period, array $filters, string $kind, array $keys): array
    {
        $issued = $this->rows->for($user, $period, $filters)->filter(static fn (ResultRow $row): bool => $row->issued() && $row->{$kind} !== null);
        $sum = static function (Collection $rows) use ($kind, $keys): array {
            $sums = array_fill_keys($keys, 0);
            foreach ($rows as $row) {
                foreach ($keys as $key) {
                    $sums[$key] += (int) ($row->{$kind}[$key] ?? 0);
                }
            }

            return $kind === 'tasks' ? self::tasks($sums) : $sums;
        };

        return [
            'people' => $issued->groupBy(static fn (ResultRow $row): int => $row->employee->id)->map(static fn (Collection $own): array => [
                'employee' => EmployeeStub::from($own->first()->employee),
                'unit'     => self::named($own->last()->unit),
                'quarters' => $own->count(),
                $kind      => $sum($own),
            ])->values()->all(),
            'units'  => $issued->groupBy(static fn (ResultRow $row): int => $row->unit->id ?? 0)->map(static fn (Collection $own): array => [
                'unit'   => self::named($own->first()->unit),
                'people' => $own->unique(static fn (ResultRow $row): int => $row->employee->id)->count(),
                $kind    => $sum($own),
            ])->sortBy(static fn (array $unit): array => [$unit['unit'] === null, $unit['unit']['name'] ?? ''])->values()->all(),
            'totals' => ['people' => $issued->unique(static fn (ResultRow $row): int => $row->employee->id)->count()] + $sum($issued),
        ];
    }

    /**
     * The training needs entered (§13), by unit at closing: a person once a
     * quarter, only where something was written.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function training(User $user, ReportPeriod $period, array $filters): array
    {
        $needs = $this->rows->for($user, $period, $filters)->filter(static fn (ResultRow $row): bool => $row->issued() && trim((string) $row->trainingNeed) !== '');

        return [
            'count' => $needs->count(),
            'units' => $needs->groupBy(static fn (ResultRow $row): int => $row->unit->id ?? 0)->map(static fn (Collection $own): array => [
                'unit'   => self::named($own->first()->unit),
                'people' => $own->map(static fn (ResultRow $row): array => [
                    'employee'      => EmployeeStub::from($row->employee),
                    'quarter'       => $row->quarter->number,
                    'label'         => $row->quarter->label(),
                    'training_need' => trim((string) $row->trainingNeed),
                ])->values()->all(),
            ])->sortBy(static fn (array $unit): array => [$unit['unit'] === null, $unit['unit']['name'] ?? ''])->values()->all(),
        ];
    }

    /**
     * The deepest unit on every path.
     *
     * @param  list<list<int>>  $paths  each from a unit up to the root
     */
    private static function meeting(array $paths): int
    {
        $shared = count($paths) === 1 ? $paths[0] : array_intersect(...$paths);

        return (int) Arr::first($paths[0], static fn (int $unitId): bool => in_array($unitId, $shared, true));
    }

    /** One the caller reaches in some quarter; never themselves. */
    private function reachable(User $user, int $employeeId): Employee
    {
        if (! $this->reach->evaluations($user)->where('employee_id', $employeeId)->exists()) {
            throw PerformanceException::forbidden(self::CANNOT_EMPLOYEE);
        }

        return Employee::withTrashed()->findOrFail($employeeId);
    }

    /** @return array<string, mixed> */
    private static function quarter(ResultRow $row): array
    {
        return [
            'year'              => $row->quarter->year,
            'quarter'           => $row->quarter->number,
            'label'             => $row->quarter->label(),
            'state'             => $row->state,
            'result'            => self::decimal($row->result),
            'band'              => $row->band?->value,
            'band_label'        => $row->band?->label(),
            'not_issued_reason' => $row->notIssuedReason === null ? null : ['value' => $row->notIssuedReason->value, 'label' => $row->notIssuedReason->label()],
            'unit'              => self::named($row->unit),
            'criteria'          => array_map(static fn (int $criterion, ?float $score): array => ['criterion' => $criterion, 'label' => Criterion::from($criterion)->label(), 'score' => $score], array_keys($row->criteria), $row->criteria),
            'attendance'        => $row->attendance,
            'tasks'             => self::tasks($row->tasks),
            'training_need'     => $row->trainingNeed,
        ];
    }

    /**
     * @param  ?array{counted: int, on_time: int, late: int, not_done: int}  $tasks
     * @return ?array<string, mixed>
     */
    private static function tasks(?array $tasks): ?array
    {
        if ($tasks === null) {
            return null;
        }
        $ratio = TaskPerformance::ratio($tasks['on_time'], $tasks['late'], $tasks['counted']);

        return $tasks + ['on_time_rate' => $ratio === null ? null : round($ratio * 100, 1)];
    }

    /**
     * @param  Collection<int, ResultRow>  $rows
     * @return list<float>
     */
    private static function results(Collection $rows): array
    {
        return $rows->where('state', ResultRow::ISSUED)->map(static fn (ResultRow $row): float => (float) $row->result)->values()->all();
    }

    private static function decimal(?float $value): ?string
    {
        return $value === null ? null : number_format($value, 1, '.', '');
    }

    /** @return array{id: int, name: string}|null */
    private static function named(?Department $unit): ?array
    {
        return $unit === null ? null : ['id' => (int) $unit->id, 'name' => $unit->name];
    }
}
