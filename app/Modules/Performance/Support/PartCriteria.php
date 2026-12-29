<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Models\PerformanceEvaluation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which criteria each part is asked for (evaluation design §5). One weighing
 * nothing is asked of nobody (plan G6); HR's manager's own evaluation is all
 * the manager's part (plan G7).
 */
final class PartCriteria
{
    private const MANAGER = [Criterion::Conduct, Criterion::Tasks, Criterion::Quality, Criterion::Competencies, Criterion::Cooperation, Criterion::Safety];

    private const HR = [Criterion::Attendance, Criterion::Conduct, Criterion::HumanResources];

    /** @return list<Criterion> */
    public static function for(PerformanceEvaluation $evaluation, EvaluationPart $part): array
    {
        $weights = $evaluation->templateVersion->weights();

        return array_values(array_filter(self::asked($evaluation->whole, $part), static fn (Criterion $criterion): bool => $weights[$criterion->value] > 0));
    }

    /** @return list<Criterion> whatever they weigh */
    public static function asked(bool $whole, EvaluationPart $part): array
    {
        return match (true) {
            $whole && $part === EvaluationPart::Manager => Criterion::cases(),
            $whole                                      => [],
            $part === EvaluationPart::Manager           => self::MANAGER,
            default                                     => self::HR,
        };
    }

    /**
     * The evaluations whose part has anything to score, as `for()` says one
     * by one.
     *
     * @param  Builder<PerformanceEvaluation>  $query
     * @return Builder<PerformanceEvaluation>
     */
    public static function askedOf(Builder $query, EvaluationPart $part): Builder
    {
        $weighs = static fn (Builder $version) => $version->where(static function (Builder $any) use ($part): void {
            foreach (self::asked(false, $part) as $criterion) {
                $any->orWhere("weight_{$criterion->value}", '>', 0);
            }
        });

        return $part === EvaluationPart::Hr
            ? $query->where('whole', false)->whereHas('templateVersion', $weighs)
            : $query->where(static fn (Builder $q) => $q->where('whole', true)->orWhereHas('templateVersion', $weighs));
    }

    /** Whether every part anyone is asked for has been submitted. */
    public static function complete(PerformanceEvaluation $evaluation): bool
    {
        foreach (EvaluationPart::cases() as $part) {
            if (! $evaluation->isSubmitted($part) && self::for($evaluation, $part) !== []) {
                return false;
            }
        }

        return true;
    }
}
