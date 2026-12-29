<?php

declare(strict_types=1);

namespace App\Modules\Performance\Models\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Carbon;

/**
 * A version in force from a quarter's first day until the next one (plan F3).
 *
 * @property Carbon $effective_from
 */
trait TakesEffectByQuarter
{
    /** Where every chain of versions starts: before any quarter evaluated. */
    public const FIRST_DAY = '2000-01-01';

    public function isFirst(): bool
    {
        return $this->effective_from->toDateString() === self::FIRST_DAY;
    }

    /**
     * Stored as a plain Y-m-d date, as the seeding migration writes it, so the
     * unique index compares like with like on every database (ShiftRule).
     */
    protected function effectiveFrom(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): Carbon => Carbon::parse($value),
            set: static fn (mixed $value): string => CarbonImmutable::parse($value)->toDateString(),
        );
    }
}
