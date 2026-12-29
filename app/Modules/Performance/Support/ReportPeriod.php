<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/** What a report reads (plan R4): a year, or one of its quarters. */
final readonly class ReportPeriod
{
    public function __construct(public int $year, public ?int $quarter = null) {}

    /** @return list<Quarter> */
    public function quarters(): array
    {
        return array_map(fn (int $number): Quarter => new Quarter($this->year, $number), $this->quarter === null ? [1, 2, 3, 4] : [$this->quarter]);
    }

    public function label(): string
    {
        return $this->quarter === null ? (string) $this->year : (new Quarter($this->year, $this->quarter))->label();
    }

    /** @return array{year: int, quarter: ?int, label: string} */
    public function toArray(): array
    {
        return ['year' => $this->year, 'quarter' => $this->quarter, 'label' => $this->label()];
    }
}
