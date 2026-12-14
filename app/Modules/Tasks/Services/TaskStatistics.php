<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Tasks\Models\Task;
use App\Shared\Support\RequestRowScopes;
use Carbon\CarbonImmutable;

/**
 * HR's counts and ratios (tasks design §9.4, T16.3; plan F8, Q14, Q16): per
 * employee, per unit and in total, read from `TaskPerformance::summarise` —
 * the evaluation's own numbers. No title, description or comment.
 *
 * An employee is placed and reached by their CURRENT unit, as in every HR
 * report (Q14); departed employees still count for the period. Only those
 * with a task in it are listed (Q16).
 */
final class TaskStatistics
{
    private const PERMISSION = 'tasks.statistics.view';

    /** The counts a unit row and the totals sum. */
    private const SUMMED = [
        'counted', 'on_time', 'late', 'not_done', 'pending_review', 'upcoming',
        'cancelled_excluded', 'returns', 'extensions_approved',
    ];

    public function __construct(private readonly TaskPerformance $performance) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, employees: array<int, array<string, mixed>>, units: array<int, array<string, mixed>>, totals: array<string, mixed>}
     */
    public function for(User $user, string $from, string $to, array $filters): array
    {
        $from = CarbonImmutable::parse($from)->toDateString();
        $to = CarbonImmutable::parse($to)->toDateString();

        // A due date moves at most MAX_DAYS forward (§7): a task due that
        // long before the period may still fall in it.
        $candidates = Task::query()
            ->select('assignee_id')
            ->whereBetween('due_date', [CarbonImmutable::parse($from)->subDays(TaskCalendar::MAX_DAYS)->toDateString(), $to]);

        $employees = RequestRowScopes::forUser($user, self::PERMISSION)
            ->applyTo(Employee::withTrashed()->matchingPeople($filters))
            ->whereIn('id', $candidates)
            ->with(['department' => static fn ($query) => $query->withTrashed()])
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get();

        $summary = $this->performance->summarise($employees->modelKeys(), $from, $to);
        $rows = [];

        foreach ($employees as $employee) {
            $counts = $summary[(int) $employee->getKey()];

            if ($counts['counted'] + $counts['upcoming'] === 0) {
                continue;
            }

            $rows[] = [
                'employee'   => EmployeeStub::from($employee),
                'department' => self::unitOf($employee),
                ...array_intersect_key($counts, array_flip(self::SUMMED)),
                'on_time_rate' => self::rate($counts['on_time'], $counts['late'], $counts['counted']),
                'applicable'   => $counts['applicable'],
            ];
        }

        return [
            'from'      => $from,
            'to'        => $to,
            'employees' => $rows,
            'units'     => self::units($rows),
            'totals'    => self::sum($rows),
        ];
    }

    /**
     * One row per current unit, its own members only (plan F8), by name;
     * employees without a unit last.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function units(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $groups[$row['department']['id'] ?? 0][] = $row;
        }

        $units = [];

        foreach ($groups as $members) {
            $units[] = ['department' => $members[0]['department'], ...self::sum($members)];
        }

        usort($units, static fn (array $a, array $b): int => [$a['department'] === null, $a['department']['name'] ?? '']
            <=> [$b['department'] === null, $b['department']['name'] ?? '']);

        return $units;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private static function sum(array $rows): array
    {
        $sum = ['employees' => count($rows)] + array_fill_keys(self::SUMMED, 0);

        foreach ($rows as $row) {
            foreach (self::SUMMED as $key) {
                $sum[$key] += $row[$key];
            }
        }

        $sum['on_time_rate'] = self::rate($sum['on_time'], $sum['late'], $sum['counted']);

        return $sum;
    }

    /** The ratio as a percentage, one decimal, like `attendance_rate`. */
    private static function rate(int $onTime, int $late, int $counted): ?float
    {
        $ratio = TaskPerformance::ratio($onTime, $late, $counted);

        return $ratio === null ? null : round($ratio * 100, 1);
    }

    /** @return array{id: int, name: string}|null */
    private static function unitOf(Employee $employee): ?array
    {
        $unit = $employee->department;

        return $unit === null ? null : ['id' => (int) $unit->getKey(), 'name' => $unit->name];
    }
}
