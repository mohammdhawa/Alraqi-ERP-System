<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Shared\Services\AccessScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who opens an evaluation, and what of it (evaluation design §10): the one
 * rule, as queries. Nobody opens their own here, whatever they hold.
 *
 * THE WORK on the route is for المدير العام, HR's manager, whoever holds
 * `performance.evaluations.view` over its unit, and whoever it waits on.
 * Every other manager over the person reads what was approved.
 */
class EvaluationReaders
{
    public const PERMISSION = 'performance.evaluations.view';

    public function __construct(
        private readonly EvaluationSteps $steps,
        private readonly EntryPeople $entry,
        private readonly AccessScope $scopes,
    ) {}

    /** @return Builder<PerformanceEvaluation> those whose work this user sees, if not withheld */
    public function seesWork(User $user): Builder
    {
        $query = $this->others($user);
        $me = $user->employee?->id;

        if ($me !== null && in_array($me, [$this->steps->generalManagerId(), $this->steps->hrManagerId()], true)) {
            return $query;
        }
        $scope = $this->scopes->for($user, self::PERMISSION);

        return $scope->isUnrestricted() ? $query : $query->where(fn (Builder $either) => $either
            ->whereIn('department_id', $scope->departmentIds())
            ->orWhereIn('id', array_keys($this->steps->awaiting($user))));
    }

    /** @return Builder<PerformanceEvaluation> those, and what was concluded of those this user is over */
    public function openable(User $user): Builder
    {
        return $this->others($user)->where(fn (Builder $either) => $either
            ->whereIn('id', $this->seesWork($user)->select('id'))
            ->orWhere(fn (Builder $theirs) => $this->entry->over($theirs->concluded(), $user->employee)));
    }

    /**
     * While in entry, no score is shown to whoever may come to enter a part:
     * neither party reads the other's before giving theirs (plan H7).
     *
     * @return Builder<PerformanceEvaluation>
     */
    public function withheld(User $user): Builder
    {
        $query = PerformanceEvaluation::query()->where('status', EvaluationStatus::Entry);
        $me = $user->employee;

        return $me === null ? $query->whereRaw('1 = 0') : $query->where(fn (Builder $any) => $any
            ->where(fn (Builder $theirs) => $this->entry->over($theirs, $me))
            ->orWhere('evaluator_id', $me->id)
            ->orWhere('manager_submitted_by', $me->id)
            ->orWhereIn('id', $this->entry->enterable($user, EvaluationPart::Hr)->select('id')));
    }

    /** @return Builder<PerformanceEvaluation> opened with their evidence and notes */
    public function inFull(User $user): Builder
    {
        return $this->openable($user)->whereNotIn('id', $this->withheld($user)->select('id'));
    }

    /** @return Builder<PerformanceEvaluation> */
    private function others(User $user): Builder
    {
        return PerformanceEvaluation::query()->where('employee_id', '!=', $user->employee?->id ?? 0);
    }
}
