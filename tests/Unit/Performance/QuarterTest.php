<?php

declare(strict_types=1);

namespace Tests\Unit\Performance;

use App\Modules\Performance\Support\Quarter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class QuarterTest extends TestCase
{
    public function test_a_quarter_knows_its_days(): void
    {
        $first = new Quarter(2027, 1);

        $this->assertSame(['2027-01-01', '2027-03-31', 90], [$first->startsOn(), $first->endsOn(), $first->days()]);
        $this->assertSame(91, (new Quarter(2028, 1))->days());
        $this->assertSame('2027-12-31', (new Quarter(2027, 4))->endsOn());
        $this->assertEquals($first, Quarter::of('2027-03-31'));
        $this->assertEquals(new Quarter(2027, 2), Quarter::of('2027-04-01'));
        $this->assertEquals(new Quarter(2026, 4), $first->previous());
        $this->assertEquals($first, (new Quarter(2027, 2))->previous());
        $this->assertSame('الربع الأول 2027', $first->label());
        $this->assertSame('الربع الرابع 2027', (new Quarter(2027, 4))->label());
    }

    public function test_there_are_four(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Quarter(2027, 5);
    }
}
