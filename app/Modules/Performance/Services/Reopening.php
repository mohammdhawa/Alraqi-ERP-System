<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use Illuminate\Support\Facades\DB;

/**
 * Documented reopening (evaluation design §11.6): HR's manager sends a settled
 * evaluation through the whole route again. What was approved stands, for
 * everyone who reads it, until the new result is.
 */
class Reopening
{
    public function __construct(
        private readonly EvaluationSteps $steps,
        private readonly EvaluationRoute $route,
        private readonly CyclePeople $people,
        private readonly QuarterDays $days,
        private readonly CycleStart $start,
    ) {}

    public function reopen(PerformanceEvaluation $evaluation, User $user, string $reason): PerformanceEvaluation
    {
        return DB::transaction(function () use ($evaluation, $user, $reason): PerformanceEvaluation {
            $evaluation = PerformanceEvaluation::query()->lockForUpdate()->findOrFail($evaluation->getKey());

            if (! $this->reopens($evaluation, $user)) {
                throw PerformanceException::forbidden(EvaluationRoute::NOT_YOURS);
            }
            if (! $evaluation->status->isOver()) {
                throw new PerformanceException('هذا التقييم ما زال في مساره.');
            }
            if ($evaluation->reviewRequest?->isOpen()) {
                throw new PerformanceException('أغلق طلب المراجعة أولاً.');
            }

            $evaluation->fill($this->readAgain($evaluation));
            $this->route->reopen($evaluation, $user, $reason);

            return $evaluation;
        });
    }

    public function mayReopen(PerformanceEvaluation $evaluation, User $user): bool
    {
        return $evaluation->status->isOver() && ! $evaluation->reviewRequest?->isOpen() && $this->reopens($evaluation, $user);
    }

    /** HR's manager; المدير العام for that manager's own, and while the post is vacant. */
    private function reopens(PerformanceEvaluation $evaluation, User $user): bool
    {
        $hrManager = $this->steps->hrManagerId();
        $holder = in_array($hrManager, [null, (int) $evaluation->employee_id], true) ? $this->steps->generalManagerId() : $hrManager;

        return $user->employee !== null && $user->employee->id === $holder && $holder !== (int) $evaluation->employee_id;
    }

    /**
     * The person as they stand in the quarter today (plan H16). One never
     * issued is placed as on the day entry starts, and refused while a reason
     * still applies; one published keeps its unit and evaluator, and takes
     * only the days.
     *
     * @return array<string, mixed>
     */
    private function readAgain(PerformanceEvaluation $evaluation): array
    {
        $cycle = $evaluation->cycle;
        $person = $this->people->for($cycle)[$evaluation->employee_id] ?? null;

        if ((int) $evaluation->employee_id === $this->steps->generalManagerId()) {
            throw $this->stillSo(NotIssuedReason::NoManager);
        }
        if ($person === null) {
            return $evaluation->status === EvaluationStatus::Published ? [] : throw new PerformanceException('لم يعد هذا الموظف ضمن هذه الدورة.');
        }

        $one = collect([(int) $evaluation->employee_id => $person]);
        $figures = $this->days->for($one, $cycle->period())[$evaluation->employee_id];
        $days = CycleStart::days($person, $figures);
        if ($evaluation->status === EvaluationStatus::Published) {
            return $days;
        }

        $reason = CycleStart::reasonNotIssued($person, $figures, $cycle->ruleVersion->rules()->minDayShare);
        if ($reason !== null) {
            throw $this->stillSo($reason);
        }

        // Once scored it keeps the form it was scored on.
        return $days + CycleStart::place($person) + ($evaluation->scores()->exists() ? [] : $this->start->forms($one, $cycle->period())[$evaluation->employee_id]);
    }

    private function stillSo(NotIssuedReason $reason): PerformanceException
    {
        return new PerformanceException("ما زال السبب قائماً: {$reason->label()}.");
    }
}
