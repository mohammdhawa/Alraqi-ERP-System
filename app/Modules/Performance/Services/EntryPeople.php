<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\HrSenders;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\PartCriteria;
use App\Shared\Services\AccessScope;
use App\Shared\Support\RowScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who enters which part of an evaluation (evaluation design §9.4, §9.5; plan
 * G11, G12). The one rule, as a query: the lists, the reads, the writes and
 * the notifications all ask here, so they cannot differ.
 *
 * THE MANAGER'S PART follows position: the evaluator, and once the deadline
 * has passed whoever manages a unit above theirs. HR'S PART follows the
 * permission within its scope, and is closed to every manager over the person,
 * late or not: they may come to enter the other part, and neither is read before
 * the other. Nobody enters their own evaluation, nor both parts of one.
 */
class EntryPeople
{
    public const PERMISSION = 'performance.evaluations.score';

    public const CANNOT_OPEN = 'لا يمكنك فتح هذا التقييم.';

    public function __construct(
        private readonly AttendanceCalendar $calendar,
        private readonly CycleDeadlines $deadlines,
        private readonly UnitManagers $managers,
        private readonly HrSenders $hr,
        private readonly AccessScope $scopes,
    ) {}

    public function employeeOf(User $user): Employee
    {
        return $user->employee ?? throw PerformanceException::forbidden(self::CANNOT_OPEN);
    }

    /** By position alone, whatever the part's state. */
    public function mayEnter(PerformanceEvaluation $evaluation, EvaluationPart $part, User $user): bool
    {
        return $this->entering($user, $part)->whereKey($evaluation->getKey())->exists();
    }

    public function mayRead(PerformanceEvaluation $evaluation, EvaluationPart $part, User $user): bool
    {
        return $this->readable($user, $part)->whereKey($evaluation->getKey())->exists();
    }

    /** @return Builder<PerformanceEvaluation> those in entry whose part this user may enter, submitted or not */
    public function enterable(User $user, EvaluationPart $part): Builder
    {
        return $this->entering($user, $part)->where('status', EvaluationStatus::Entry);
    }

    /** @return Builder<PerformanceEvaluation> those whose part this user may enter or submitted, at any status */
    public function readable(User $user, EvaluationPart $part): Builder
    {
        return PerformanceEvaluation::query()->where(fn (Builder $either) => $either
            ->whereIn('id', $this->entering($user, $part)->select('id'))
            ->orWhere($part->key().'_submitted_by', $user->employee?->id ?? 0));
    }

    /** @return EloquentCollection<int, User> whoever holds the permission at any scope, by an ordinary active account of an employee's */
    public function scorers(): EloquentCollection
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('employee')
            ->whereHas('roles.permissions', static fn (Builder $query) => $query->where('name', self::PERMISSION))
            ->with('employee')->orderBy('id')->get()
            ->filter(fn (User $user): bool => $this->isScorer($user))->values();
    }

    /**
     * Whether this scorer's grant reaches the unit, and the person is neither
     * them nor someone they evaluate or manage.
     *
     * @param  list<int>  $managed  from `managedBy()`
     */
    public function scores(User $scorer, RowScope $scope, array $managed, int $employeeId, ?int $departmentId, ?int $evaluatorId, ?int $hrManagerId): bool
    {
        return ! in_array((int) $scorer->employee_id, [$employeeId, $evaluatorId, $hrManagerId], true)
            && ! in_array($departmentId, $managed, true) && $scope->covers($departmentId);
    }

    /** @return list<int> the unit this employee manages and every one under it; the board is no step */
    public function managedBy(Employee $manager): array
    {
        $unit = $this->managers->unitOf($manager);

        return $unit === null || $unit->code === config('performance.board_unit_code') ? [] : array_values(Department::subtreeIds([$unit->id]));
    }

    /**
     * Those this employee is over: in the subtree of the unit they manage,
     * but whoever was evaluated as its manager before them, and whoever
     * manages a unit above it today. The board is no step.
     *
     * @param  Builder<PerformanceEvaluation>  $query
     * @return Builder<PerformanceEvaluation>
     */
    public function over(Builder $query, ?Employee $manager): Builder
    {
        $unit = $manager === null ? null : $this->managers->unitOf($manager);

        if ($unit === null || $unit->code === config('performance.board_unit_code')) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->whereIn('department_id', Department::subtreeIds([$unit->id]))
            ->where(static fn (Builder $q) => $q->where('as_manager', false)->orWhere('department_id', '!=', $unit->id))
            ->whereNotIn('employee_id', $this->managersFrom($unit));
    }

    public function scopeOf(User $scorer): RowScope
    {
        return $this->scopes->for($scorer, self::PERMISSION);
    }

    public function hrManagerId(): ?int
    {
        $id = $this->hr->hrUnit()?->manager_id;

        return $id === null ? null : (int) $id;
    }

    /** @return Builder<PerformanceEvaluation> */
    private function entering(User $user, EvaluationPart $part): Builder
    {
        $query = PerformanceEvaluation::query();
        $me = $user->employee?->id;

        if ($me === null || ($part === EvaluationPart::Hr && ! $this->mayScore($user, $me))) {
            return $query->whereRaw('1 = 0');
        }

        PartCriteria::askedOf($query, $part)->where('employee_id', '!=', $me);

        if ($part === EvaluationPart::Manager) {
            return $query
                ->where(static fn (Builder $q) => $q->whereNull('hr_submitted_by')->orWhere('hr_submitted_by', '!=', $me))
                ->where(function (Builder $q) use ($user, $me): void {
                    $q->where('evaluator_id', $me)
                        // Returned to whoever had submitted it, too.
                        ->orWhere(static fn (Builder $back) => $back->where('manager_submitted_by', $me)->whereNull('manager_submitted_at'))
                        ->orWhere(fn (Builder $over) => $this->passedUpTo($over, $user->employee));
                });
        }

        $scope = $this->scopeOf($user);

        $managed = $this->managedBy($user->employee);

        return $query
            ->where(static fn (Builder $q) => $q->whereNull('department_id')->orWhereNotIn('department_id', $managed))
            ->where(static fn (Builder $q) => $q->whereNull('evaluator_id')->orWhere('evaluator_id', '!=', $me))
            ->where(static fn (Builder $q) => $q->whereNull('manager_submitted_by')->orWhere('manager_submitted_by', '!=', $me))
            ->when(! $scope->isUnrestricted(), static fn (Builder $q) => $q->whereIn('department_id', $scope->departmentIds()));
    }

    private function mayScore(User $user, int $employeeId): bool
    {
        return $this->isScorer($user) && $employeeId !== $this->hrManagerId();
    }

    /** The administrator's bypass is not a grant: they enter nothing by it (plan G12). */
    private function isScorer(User $user): bool
    {
        return ! $user->isSuperAdmin() && $user->hasPermission(self::PERMISSION);
    }

    /**
     * Past their deadline, in the subtree of the unit this employee manages,
     * and given to someone below it: not to the manager of this unit's own
     * chain, whom its manager stands under (plan G11). The board is no step.
     *
     * @param  Builder<PerformanceEvaluation>  $query
     */
    private function passedUpTo(Builder $query, Employee $manager): void
    {
        $unit = $this->managers->unitOf($manager);
        $above = $unit === null ? [] : $this->managersFrom($unit);

        $this->over($query, $manager)
            // One returned has days of its own (plan H4).
            ->where(fn (Builder $q) => $q->whereNull('entry_due_on')->orWhereDate('entry_due_on', '<', $this->calendar->today()))
            ->where(static fn (Builder $q) => $q->whereNull('evaluator_id')->orWhereNotIn('evaluator_id', $above))
            ->where(function (Builder $q): void {
                $q->whereRaw('1 = 0');
                foreach ($this->late() as $cycleId => $divisions) {
                    $q->orWhere(static fn (Builder $late) => $late->where('cycle_id', $cycleId)->where(static fn (Builder $in) => $in
                        ->whereIn('division_id', array_filter($divisions))
                        ->when(in_array(null, $divisions, true), static fn (Builder $none) => $none->orWhereNull('division_id'))));
                }
            });
    }

    /** @return list<int> whoever manages this unit, and each one above it */
    private function managersFrom(Department $unit): array
    {
        $unit->loadAncestors();
        $managers = [];
        for ($above = $unit; $above !== null; $above = $above->parent) {
            $managers[] = (int) $above->manager_id;
        }

        return $managers;
    }

    /** @return array<int, array<int, ?int>> cycle with anyone in entry → their divisions whose deadline has passed */
    private function late(): array
    {
        $today = $this->calendar->today();
        $late = [];

        $inEntry = static fn (Builder|HasMany $query) => $query->where('status', EvaluationStatus::Entry);
        $cycles = PerformanceCycle::query()->whereHas('evaluations', $inEntry)->whereDate('entry_due_on', '<', $today)->with('extensions')->get();
        foreach ($cycles as $cycle) {
            $divisions = $inEntry($cycle->evaluations())->distinct()->pluck('division_id')->map(static fn (mixed $id): ?int => $id === null ? null : (int) $id);
            $late[$cycle->id] = $divisions->filter(fn (?int $id): bool => $this->deadlines->dueOn($cycle, $id) < $today)->values()->all();
        }

        return array_filter($late);
    }
}
