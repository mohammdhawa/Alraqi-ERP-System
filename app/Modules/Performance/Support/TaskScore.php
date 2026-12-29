<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/**
 * Criterion 03's proposed score (evaluation design §8.2) from the share of
 * counted tasks done on time, a late one worth half. In whole numbers, so
 * exactly a threshold meets it.
 */
final class TaskScore
{
    public static function of(int $onTime, int $late, int $counted, PerformanceRules $rules): int
    {
        foreach ($rules->tasks as $score => $percent) {
            if ((2 * $onTime + $late) * 100 >= $percent * 2 * $counted) {
                return $score;
            }
        }

        return 1;
    }
}
