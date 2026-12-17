<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceScore;
use Illuminate\Support\Collection;

/**
 * The result (evaluation design §9.2): each scored criterion's share of five
 * by its weight, over the weights scored, one decimal, half up. A criterion
 * two parties score is their average; «غير متاح» from one leaves the other's,
 * from both leaves the weight out.
 */
final readonly class EvaluationResult
{
    private function __construct(
        public int $weightsScored,
        public ?float $result,
    ) {}

    /**
     * In whole numbers throughout: a criterion's score is held doubled, so an
     * average of two needs no half.
     *
     * @param  array<int, int>  $weights  by criterion number
     * @param  Collection<int, PerformanceScore>  $scores
     */
    public static function of(array $weights, Collection $scores): self
    {
        $sum = $scored = 0;

        foreach ($scores->whereNotNull('score')->groupBy(static fn (PerformanceScore $score): int => $score->criterion->value) as $criterion => $given) {
            $weight = $weights[$criterion] ?? 0;
            $sum += $weight * intdiv(2 * $given->sum('score'), $given->count());
            $scored += $weight;
        }

        // Σ doubled × weight, over 10 × the weights, is the share; in tenths of a percent, × 1000.
        return new self($scored, $scored === 0 ? null : intdiv(200 * $sum + $scored, 2 * $scored) / 10);
    }

    /**
     * As the evaluation stores it. Under the least weight that must be scored
     * there is no result, and verification will end it as not issued
     * (evaluation design §9.2).
     *
     * @param  Collection<int, PerformanceScore>  $scores
     * @return array{weights_scored: int, result: ?float, band: ?Band}
     */
    public static function columns(PerformanceEvaluation $evaluation, Collection $scores): array
    {
        $given = self::of($evaluation->templateVersion->weights(), $scores);
        $result = $given->weightsScored >= $evaluation->cycle->ruleVersion->rules()->minWeightShare ? $given->result : null;

        return ['weights_scored' => $given->weightsScored, 'result' => $result, 'band' => $result === null ? null : Band::of($result)];
    }
}
