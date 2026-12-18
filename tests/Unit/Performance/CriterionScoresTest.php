<?php

declare(strict_types=1);

namespace Tests\Unit\Performance;

use App\Modules\Performance\Support\CriterionScores;
use PHPUnit\Framework\TestCase;

/** A criterion's figure in a report (plan R5): its final score as the result reads it, from a version's snapshot. */
class CriterionScoresTest extends TestCase
{
    public function test_a_criterion_reads_as_the_result_reads_it(): void
    {
        $this->assertSame([1 => 4.0, 2 => 3.5, 3 => 5.0, 8 => null], CriterionScores::of($this->snapshot([
            1 => ['hr' => 4], 2 => ['manager' => 3, 'hr' => 4], 3 => ['manager' => 5], 8 => ['manager' => 'n/a'],
        ])));
        $this->assertSame([2 => 4.0], CriterionScores::of($this->snapshot([2 => ['manager' => 'n/a', 'hr' => 4]])));
        $this->assertSame([], CriterionScores::of(['criteria' => []]));
    }

    /**
     * In `EvaluationDetail::of()`'s shape: a side not given is null.
     *
     * @param  array<int, array<string, int|string>>  $given  criterion → side → score, or 'n/a'
     * @return array<string, mixed>
     */
    private function snapshot(array $given): array
    {
        $criteria = [];
        foreach ($given as $criterion => $sides) {
            $row = ['criterion' => $criterion, 'manager' => null, 'hr' => null];
            foreach ($sides as $side => $score) {
                $row[$side] = ['score' => $score === 'n/a' ? null : $score, 'not_available' => $score === 'n/a', 'figures' => null];
            }
            $criteria[] = $row;
        }

        return ['criteria' => $criteria];
    }
}
