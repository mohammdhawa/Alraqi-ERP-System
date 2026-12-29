<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\Performance\Enums\Band;

/**
 * The year's result (evaluation design §11.5): the average of its published
 * quarters, one decimal, half up, with the same bands, and how many quarters
 * it is of. In reports only: the employee never reads it.
 */
final class AnnualResult
{
    /**
     * @param  array<int, float>  $results  the year's published quarters
     * @return ?array{result: string, band: int, band_label: string, quarters: int}
     */
    public static function of(array $results): ?array
    {
        $average = self::average($results);
        if ($average === null) {
            return null;
        }
        $band = Band::of((float) $average);

        return ['result' => $average, 'band' => $band->value, 'band_label' => $band->label(), 'quarters' => count($results)];
    }

    /**
     * Results averaged as a result is: one decimal, half up. In tenths
     * throughout, as a result has one decimal.
     *
     * @param  array<int, float>  $results
     */
    public static function average(array $results): ?string
    {
        $count = count($results);
        if ($count === 0) {
            return null;
        }
        $tenths = array_sum(array_map(static fn (float $result): int => (int) round($result * 10), $results));

        return number_format(intdiv(2 * $tenths + $count, 2 * $count) / 10, 1, '.', '');
    }
}
