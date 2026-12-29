<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services\Reports;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\EntryPeople;
use App\Modules\Performance\Services\EvaluationSteps;
use App\Modules\Performance\Services\ManagersToday;
use App\Shared\Services\AccessScope;
use App\Shared\Support\RowScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose results a report reads, and who is on the monthly board (evaluation
 * design §13; plan R1, R2): the one rule, as queries.
 *
 * المدير العام and HR's manager read everyone. A manager reads those they are
 * over, as they would open their evaluations: never whoever held the post
 * before them, nor anyone over them today. `performance.reports.view` widens
 * that by its scope: a quarter's people by the unit stored on the evaluation,
 * the board's by the unit they are in today. NOBODY reaches their own, in a
 * row or a total, whatever they hold (§10).
 */
class ReportReach
{
    public const PERMISSION = 'performance.reports.view';

    public const CANNOT = 'لا يمكنك الاطلاع على تقارير الأداء.';

    public function __construct(
        private readonly EntryPeople $entry,
        private readonly ManagersToday $managersToday,
        private readonly UnitManagers $managers,
        private readonly EvaluationSteps $steps,
        private readonly AccessScope $scopes,
    ) {}

    /** @return Builder<PerformanceEvaluation> every evaluation this user reaches, at any status */
    public function evaluations(User $user): Builder
    {
        $query = PerformanceEvaluation::query()->where('employee_id', '!=', $user->employee?->id ?? 0);
        $scope = $this->scopeOf($user);

        if ($scope === null) {
            return $query;
        }

        return $query->where(fn (Builder $either) => $either
            ->where(fn (Builder $over) => $this->entry->over($over, $user->employee))
            ->orWhereIn('department_id', $scope->departmentIds()));
    }

    /**
     * The board's people, departed ones too (a leaver is on the board of the
     * month they left), by the unit they are in today: a manager by the unit
     * they manage.
     *
     * @return Builder<Employee>
     */
    public function employees(User $user): Builder
    {
        $query = Employee::withTrashed()->whereKeyNot($user->employee?->id ?? 0);
        $scope = $this->scopeOf($user);

        if ($scope === null) {
            return $query;
        }

        // A manager is placed in the unit they manage, wherever they are filed.
        $units = array_fill_keys($scope->departmentIds(), true);
        $managing = $this->managers->unitsOfAll(Department::query()->get()->keyBy('id'));
        $managingHere = array_keys(array_filter($managing, static fn (int $unit): bool => isset($units[$unit])));

        return $query->where(fn (Builder $either) => $either
            ->where(fn (Builder $under) => $this->managersToday->under($under, $user->employee))
            ->orWhere(static fn (Builder $filed) => $filed->whereIn('department_id', array_keys($units))->whereNotIn('id', array_keys($managing)))
            ->orWhereIn('id', $managingHere));
    }

    /** Refused to whoever would reach nobody: neither over anyone, nor holding the permission. */
    public function assertAny(User $user): void
    {
        $me = $user->employee;

        if ($user->hasPermission(self::PERMISSION)
            || ($me !== null && (in_array($me->id, [$this->steps->generalManagerId(), $this->steps->hrManagerId()], true) || $this->entry->managedBy($me) !== []))) {
            return;
        }

        throw PerformanceException::forbidden(self::CANNOT);
    }

    /** Null when this user reaches everyone. */
    private function scopeOf(User $user): ?RowScope
    {
        $me = $user->employee?->id;
        $scope = $this->scopes->for($user, self::PERMISSION);

        return $scope->isUnrestricted() || ($me !== null && in_array($me, [$this->steps->generalManagerId(), $this->steps->hrManagerId()], true))
            ? null : $scope;
    }
}
