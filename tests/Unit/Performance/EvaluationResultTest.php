<?php

declare(strict_types=1);

namespace Tests\Unit\Performance;

use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Models\PerformanceScore;
use App\Modules\Performance\Support\EvaluationResult;
use App\Modules\Performance\Support\Weights;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EvaluationResultTest extends TestCase
{
    /**
     * @param  array<int, ?int>  $hr  criterion → score, null for «غير متاح»
     * @param  array<int, ?int>  $manager
     * @return Collection<int, PerformanceScore>
     */
    private function scores(array $hr, array $manager): Collection
    {
        $rows = collect();
        foreach ([[EvaluationPart::Hr, $hr], [EvaluationPart::Manager, $manager]] as [$part, $scores]) {
            foreach ($scores as $criterion => $score) {
                $rows->push((new PerformanceScore)->forceFill(['criterion' => $criterion, 'part' => $part, 'score' => $score, 'not_available' => $score === null]));
            }
        }

        return $rows;
    }

    public function test_a_worked_example(): void
    {
        $result = EvaluationResult::of(Weights::DEFAULT, $this->scores([1 => 5, 2 => 4, 6 => 5], [2 => 3, 3 => 4, 4 => 4, 5 => 3, 7 => 4, 8 => null]));

        $this->assertSame([90, 81.1], [$result->weightsScored, $result->result]);
        $this->assertSame(Band::VeryGood, Band::of($result->result));
    }

    public function test_all_fives_and_all_ones(): void
    {
        $all = fn (int $score): EvaluationResult => EvaluationResult::of(Weights::DEFAULT, $this->scores(
            array_fill_keys([1, 2, 6], $score),
            array_fill_keys([2, 3, 4, 5, 7, 8], $score),
        ));

        $this->assertSame([100, 100.0, Band::Excellent], [$all(5)->weightsScored, $all(5)->result, Band::of($all(5)->result)]);
        $this->assertSame([20.0, Band::Improvement], [$all(1)->result, Band::of($all(1)->result)]);
    }

    public function test_one_side_of_conduct_not_available(): void
    {
        // Attendance 5 and conduct: 15 × 100% with 10 × what conduct gives.
        $one = EvaluationResult::of(Weights::DEFAULT, $this->scores([1 => 5, 2 => null], [2 => 3]));
        $this->assertSame([25, 84.0], [$one->weightsScored, $one->result]);

        $none = EvaluationResult::of(Weights::DEFAULT, $this->scores([1 => 5, 2 => null], [2 => null]));
        $this->assertSame([15, 100.0], [$none->weightsScored, $none->result]);
    }

    public function test_a_weightless_criterion_adds_nothing(): void
    {
        $result = EvaluationResult::of([3 => 100, 4 => 0], $this->scores([], [3 => 4, 4 => 1]));

        $this->assertSame([100, 80.0], [$result->weightsScored, $result->result]);
    }

    public function test_rounding_is_half_up(): void
    {
        // Doubled scores by weight: 6×2 + 8×57 + 6×21 = 594 over 80, exactly 74.25%.
        $result = EvaluationResult::of([2 => 2, 3 => 57, 4 => 21], $this->scores([2 => 3], [2 => 3, 3 => 4, 4 => 3]));

        $this->assertSame([80, 74.3], [$result->weightsScored, $result->result]);
    }

    public function test_nothing_scored_has_no_result(): void
    {
        $result = EvaluationResult::of(Weights::DEFAULT, $this->scores([1 => null], [3 => null]));

        $this->assertSame([0, null], [$result->weightsScored, $result->result]);
    }

    /** @return array<int, array{float, Band}> */
    public static function bands(): array
    {
        return [
            [90.0, Band::Excellent], [89.9, Band::VeryGood], [75.0, Band::VeryGood], [74.9, Band::Good], [60.0, Band::Good],
            [59.9, Band::Acceptable], [50.0, Band::Acceptable], [49.9, Band::Improvement],
        ];
    }

    #[DataProvider('bands')]
    public function test_band_edges(float $result, Band $band): void
    {
        $this->assertSame($band, Band::of($result));
    }
}
