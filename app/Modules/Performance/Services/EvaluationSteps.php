<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\HrSenders;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\ReviewState;
use App\Modules\Performance\Models\PerformanceEvaluation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who holds each step of an evaluation's route (evaluation design §9.4), read
 * from the tree every time and never stored: when a post changes hands, what
 * waits passes with it. Lists, decisions, the daily message and the home card
 * all ask here. Reads the units once per call, whatever the count.
 */
class EvaluationSteps
{
    public const REVIEW = 'review';

    public const LATE_REVIEW = 'late_review';

    public const VERIFICATION = 'verification';

    public const REVIEW_REQUEST = 'review_request';

    public const REVIEW_CONFIRM = 'review_confirm';

    public function __construct(
        private readonly UnitManagers $managers,
        private readonly HrSenders $hr,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** HR's manager; null when nobody is on the post. A closed account is no vacancy (plan H3). */
    public function hrManagerId(): ?int
    {
        return $this->hr->hrUnit()?->manager?->id;
    }

    public function generalManagerId(): ?int
    {
        return $this->managers->generalManager()?->id;
    }

    /**
     * Whose decision each evaluation waits on now; null in entry and once over.
     *
     * @param  Collection<int, PerformanceEvaluation>  $evaluations
     * @return array<int, ?int> evaluation id → employee id
     */
    public function holders(Collection $evaluations): array
    {
        $above = $this->managerAbove($evaluations->where('status', EvaluationStatus::Review));
        $hrManager = $this->hrManagerId();
        $generalManager = $this->generalManagerId();

        return $evaluations->mapWithKeys(static fn (PerformanceEvaluation $evaluation): array => [$evaluation->id => match ($evaluation->status) {
            EvaluationStatus::Review       => $above[$evaluation->id],
            EvaluationStatus::Verification => $hrManager,
            EvaluationStatus::Approval     => $generalManager,
            default                        => null,
        }])->all();
    }

    /**
     * Who decides each employee's review request: the manager above whoever
     * evaluated them, whatever step that manager skips (evaluation design
     * §11.3). Above everyone, or with nobody, it is المدير العام, and with
     * that post vacant HR's manager. Never the one who asks.
     *
     * @param  Collection<int, PerformanceEvaluation>  $evaluations
     * @return array<int, ?int> evaluation id → employee id
     */
    public function reviewDeciders(Collection $evaluations): array
    {
        $above = $this->managerAbove($evaluations);

        return $evaluations->mapWithKeys(fn (PerformanceEvaluation $evaluation): array => [
            $evaluation->id => collect([$above[$evaluation->id], $this->generalManagerId(), $this->hrManagerId()])
                ->first(static fn (?int $id): bool => $id !== null && $id !== (int) $evaluation->employee_id),
        ])->all();
    }

    /**
     * Whether HR's manager has yet to confirm what `$deciderId` decided: not
     * their own decision, nor one about them or about scores they gave, nor
     * with the post vacant (plan H14).
     */
    public function needsConfirming(PerformanceEvaluation $evaluation, ?int $deciderId): bool
    {
        return ! in_array($this->hrManagerId(), [null, $deciderId, (int) $evaluation->employee_id, (int) $evaluation->manager_submitted_by], true);
    }

    /**
     * Who each open review request waits on.
     *
     * @param  Collection<int, PerformanceEvaluation>  $evaluations
     * @return array<int, ?int> evaluation id → employee id
     */
    public function reviewHolders(Collection $evaluations): array
    {
        [$deciding, $confirming] = $evaluations->partition(static fn (PerformanceEvaluation $evaluation): bool => $evaluation->reviewRequest?->state === ReviewState::Deciding);

        return $this->reviewDeciders($deciding) + $confirming->mapWithKeys(fn (PerformanceEvaluation $evaluation): array => [$evaluation->id => $this->hrManagerId()])->all();
    }

    /**
     * What waits on this user, but المدير العام's batches: reviews, overdue
     * ones HR's manager may move on, verifications, and review requests to
     * decide or confirm.
     *
     * @return array<int, string> evaluation id → the step
     */
    public function awaiting(User $user): array
    {
        $me = $user->employee?->id;
        // Only whoever manages a unit holds a step: the home page asks for everyone.
        if ($me === null || Department::query()->where('manager_id', $me)->doesntExist()) {
            return [];
        }

        $waiting = PerformanceEvaluation::query()->where('employee_id', '!=', $me)
            ->where(static fn (Builder $query) => $query->whereIn('status', [EvaluationStatus::Review, EvaluationStatus::Verification])
                // One asked while it is worked on again waits for the result.
                ->orWhere(static fn (Builder $requested) => $requested->where('status', EvaluationStatus::Published)
                    ->whereHas('reviewRequest', static fn (Builder $request) => $request->where('state', '!=', ReviewState::Closed))))
            ->with(['cycle.ruleVersion', 'reviewRequest'])->get();
        [$requested, $onRoute] = $waiting->partition(static fn (PerformanceEvaluation $evaluation): bool => $evaluation->status === EvaluationStatus::Published);
        $holders = $this->holders($onRoute);
        $deciding = $this->reviewHolders($requested);
        $isHrsManager = $me === $this->hrManagerId();
        $steps = [];

        foreach ($onRoute as $evaluation) {
            if ($holders[$evaluation->id] === $me) {
                $steps[$evaluation->id] = $evaluation->status === EvaluationStatus::Review ? self::REVIEW : self::VERIFICATION;
            } elseif ($isHrsManager && $this->isReviewOverdue($evaluation)) {
                $steps[$evaluation->id] = self::LATE_REVIEW;
            }
        }
        foreach ($requested as $evaluation) {
            if ($deciding[$evaluation->id] === $me) {
                $steps[$evaluation->id] = $evaluation->reviewRequest->state === ReviewState::Deciding ? self::REVIEW_REQUEST : self::REVIEW_CONFIRM;
            }
        }

        return $steps;
    }

    /** The days for the review have passed, and nobody has made it. */
    public function isReviewOverdue(PerformanceEvaluation $evaluation): bool
    {
        if ($evaluation->status !== EvaluationStatus::Review) {
            return false;
        }
        $since = $evaluation->status_since->toImmutable()->timezone($this->calendar->timezone());

        return $this->calendar->today() > $since->addDays($evaluation->cycle->ruleVersion->rules()->reviewDays)->toDateString();
    }

    /**
     * The first manager up the tree above whoever submitted the manager's
     * part; if they manage none of those units now, the first over the person.
     * Never the person, anyone under them, whoever took the post they were
     * evaluated in, nor whoever submitted either part. A unit with no
     * manager here, a closed account and the board are climbed past (plan H1).
     *
     * @param  Collection<int, PerformanceEvaluation>  $evaluations
     * @return array<int, ?int> evaluation id → employee id
     */
    public function managerAbove(Collection $evaluations): array
    {
        if ($evaluations->isEmpty()) {
            return [];
        }

        $units = Department::withTrashed()->get()->keyBy('id');
        $managing = $this->managers->unitsOfAll($units);
        $able = array_fill_keys(User::query()->where('is_active', true)->whereIn('employee_id', array_keys($managing))->pluck('employee_id')->all(), true);
        $above = [];

        foreach ($evaluations as $evaluation) {
            $submitter = (int) $evaluation->manager_submitted_by;
            $barred = [(int) $evaluation->employee_id, $submitter, (int) $evaluation->hr_submitted_by];
            $path = self::over(ManagersToday::pathUp($units, $evaluation->department_id), $evaluation, $managing[$evaluation->employee_id] ?? null);
            $stands = array_search($managing[$submitter] ?? null, array_map(static fn (Department $unit): int => $unit->id, $path), true);

            $above[$evaluation->id] = null;
            foreach ($stands === false ? $path : array_slice($path, $stands + 1) as $unit) {
                $manager = (int) $unit->manager_id;
                if ($unit->code !== config('performance.board_unit_code') && ($managing[$manager] ?? null) === $unit->id
                    && isset($able[$manager]) && ! in_array($manager, $barred, true)) {
                    $above[$evaluation->id] = $manager;

                    break;
                }
            }
        }

        return $above;
    }

    /**
     * Of those units, the ones over the person: none they were evaluated as
     * managing, and none up to the one they manage now.
     *
     * @param  list<Department>  $path
     * @return list<Department>
     */
    private static function over(array $path, PerformanceEvaluation $evaluation, ?int $managesNow): array
    {
        foreach ($path as $step => $unit) {
            if ($unit->id === $managesNow) {
                return array_slice($path, $step + 1);
            }
        }

        return $evaluation->as_manager ? array_slice($path, 1) : $path;
    }
}
