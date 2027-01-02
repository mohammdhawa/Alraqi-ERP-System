<?php

declare(strict_types=1);

namespace App\Shared\Export;

use Closure;

/**
 * One column of an exported table: its heading, what kind of cell it holds,
 * and how to read it from a row. Null is an empty cell.
 *
 * A date is given as `Y-m-d`. A moment is turned into its day by whoever has
 * it, in the company's time: here it could only be guessed at.
 */
final class ExportColumn
{
    public const TEXT = 'text';

    public const DATE = 'date';

    public const NUMBER = 'number';

    /** An empty cell would say there is no value (design §6.3). */
    public const WITHHELD = 'غير متاح لك';

    private ?Closure $allowed = null;

    private function __construct(
        public readonly string $heading,
        public readonly string $kind,
        private readonly Closure $value,
        public readonly float $width,
    ) {}

    public static function text(string $heading, Closure $value, float $width = 16): self
    {
        return new self($heading, self::TEXT, $value, $width);
    }

    public static function date(string $heading, Closure $value, float $width = 13): self
    {
        return new self($heading, self::DATE, $value, $width);
    }

    public static function number(string $heading, Closure $value, float $width = 12): self
    {
        return new self($heading, self::NUMBER, $value, $width);
    }

    public static function yesNo(string $heading, Closure $value, float $width = 12): self
    {
        return new self($heading, self::TEXT, static function (mixed $row) use ($value): ?string {
            $is = $value($row);

            return $is === null ? null : ($is ? 'نعم' : 'لا');
        }, $width);
    }

    /** For a row it refuses, the value is not read, and the cell says so. */
    public function onlyWhere(Closure $allowed): self
    {
        $this->allowed = $allowed;

        return $this;
    }

    public function withholds(mixed $row): bool
    {
        return $this->allowed !== null && ! ($this->allowed)($row);
    }

    public function of(mixed $row): mixed
    {
        return ($this->value)($row);
    }
}
