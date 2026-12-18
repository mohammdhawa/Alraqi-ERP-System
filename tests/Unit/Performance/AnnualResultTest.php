<?php

declare(strict_types=1);

namespace Tests\Unit\Performance;

use App\Modules\Performance\Support\AnnualResult;
use PHPUnit\Framework\TestCase;

/** The year's result (evaluation design §11.5): the average of its published quarters, one decimal, half up, with its band. */
class AnnualResultTest extends TestCase
{
    public function test_the_average_of_the_quarters_out(): void
    {
        $this->assertSame(['result' => '86.3', 'band' => 2, 'band_label' => 'جيد جداً', 'quarters' => 3], AnnualResult::of([80.0, 89.0, 90.0]));
        $this->assertSame(['result' => '90.0', 'band' => 1, 'band_label' => 'ممتاز', 'quarters' => 2], AnnualResult::of([89.9, 90.0]));
        $this->assertSame(['result' => '74.9', 'band' => 3, 'band_label' => 'جيد', 'quarters' => 4], AnnualResult::of([74.9, 74.9, 74.9, 74.9]));
        $this->assertSame('100.0', AnnualResult::of([100.0])['result']);
        $this->assertNull(AnnualResult::of([]));
    }
}
