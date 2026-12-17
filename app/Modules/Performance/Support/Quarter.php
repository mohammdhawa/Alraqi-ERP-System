<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** A calendar quarter, in company dates (Y-m-d strings, as everywhere). */
final readonly class Quarter
{
    private const ORDINALS = [1 => 'الأول', 2 => 'الثاني', 3 => 'الثالث', 4 => 'الرابع'];

    public function __construct(public int $year, public int $number)
    {
        if ($number < 1 || $number > 4) {
            throw new InvalidArgumentException("There is no quarter {$number}.");
        }
    }

    /** The quarter holding a date. */
    public static function of(string $date): self
    {
        $day = CarbonImmutable::parse($date);

        return new self($day->year, $day->quarter);
    }

    public function startsOn(): string
    {
        return $this->firstDay()->toDateString();
    }

    public function endsOn(): string
    {
        return $this->firstDay()->endOfQuarter()->toDateString();
    }

    public function days(): int
    {
        return (int) $this->firstDay()->diffInDays($this->firstDay()->addMonths(3));
    }

    public function previous(): self
    {
        return $this->number === 1 ? new self($this->year - 1, 4) : new self($this->year, $this->number - 1);
    }

    public function next(): self
    {
        return $this->number === 4 ? new self($this->year + 1, 1) : new self($this->year, $this->number + 1);
    }

    public function label(): string
    {
        return 'الربع '.self::ORDINALS[$this->number].' '.$this->year;
    }

    private function firstDay(): CarbonImmutable
    {
        return CarbonImmutable::create($this->year, ($this->number - 1) * 3 + 1, 1, 0, 0, 0, 'UTC');
    }
}
