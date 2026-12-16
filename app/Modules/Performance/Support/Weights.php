<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/** Eight whole-number weights, by criterion number, summing to 100 (evaluation design §6.1). */
final class Weights
{
    public const DEFAULT = [1 => 15, 2 => 10, 3 => 30, 4 => 15, 5 => 10, 6 => 5, 7 => 5, 8 => 10];

    /**
     * What is wrong with them, or null. Checked here rather than by rules, so
     * the sum is never judged over missing or fractional weights.
     *
     * @param  array<int|string, mixed>  $weights
     */
    public static function violation(array $weights): ?string
    {
        ksort($weights);
        $whole = array_filter($weights, static fn (mixed $weight): bool => ! is_bool($weight)
            && filter_var($weight, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]) !== false);

        if (array_keys($whole) !== range(1, 8) || count($weights) !== 8) {
            return 'أدخل وزن كل معيار من المعايير الثمانية.';
        }

        return array_sum($whole) === 100 ? null : 'مجموع الأوزان يجب أن يساوي 100.';
    }

    /**
     * The version's columns: `weight_1` … `weight_8`.
     *
     * @param  array<int, int|string>  $weights  checked by `violation()`
     * @return array<string, int>
     */
    public static function columns(array $weights): array
    {
        $columns = [];
        foreach (range(1, 8) as $criterion) {
            $columns["weight_{$criterion}"] = (int) $weights[$criterion];
        }

        return $columns;
    }
}
