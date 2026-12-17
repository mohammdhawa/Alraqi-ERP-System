<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/** Criterion 01's proposed score (evaluation design §8.1): the lower of what absences and lateness each allow. */
final class AttendanceScore
{
    public static function of(AttendanceFigures $figures, PerformanceRules $rules): ?int
    {
        if (! $figures->canRecord) {
            return null;
        }

        return min(self::within($figures->absences, $rules->absences), self::within($figures->lateOrEarly(), $rules->lateness));
    }

    /** @param  array<int, int>  $allowed  score → the most it allows, best first */
    private static function within(int $count, array $allowed): int
    {
        foreach ($allowed as $score => $most) {
            if ($count <= $most) {
                return $score;
            }
        }

        return 1;
    }
}
