<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/**
 * Each criterion's final score in a version (plan R5), as the result reads
 * it: the average of the parties who scored it, «غير متاح» left out; null
 * when nobody did.
 */
final class CriterionScores
{
    /**
     * @param  array<string, mixed>  $snapshot  as `EvaluationDetail::of()` keeps it
     * @return array<int, ?float> criterion number → its score
     */
    public static function of(array $snapshot): array
    {
        $scores = [];

        foreach ($snapshot['criteria'] ?? [] as $criterion) {
            $given = array_values(array_filter(
                [$criterion['manager']['score'] ?? null, $criterion['hr']['score'] ?? null],
                static fn (?int $score): bool => $score !== null,
            ));
            $scores[(int) $criterion['criterion']] = $given === [] ? null : round(array_sum($given) / count($given), 2);
        }

        return $scores;
    }

    /**
     * What a criterion's proposal was read from, whichever party entered it.
     *
     * @param  array<string, mixed>  $snapshot
     * @return ?array<string, mixed>
     */
    public static function figures(array $snapshot, int $criterion): ?array
    {
        foreach ($snapshot['criteria'] ?? [] as $row) {
            if ((int) $row['criterion'] === $criterion) {
                return $row['hr']['figures'] ?? $row['manager']['figures'] ?? null;
            }
        }

        return null;
    }
}
