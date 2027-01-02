<?php

declare(strict_types=1);

namespace App\Modules\Custody\Support;

/** Amounts of money, which the company keeps in dollars. */
final class Dollars
{
    /** «450$», «317.25$». */
    public static function text(string $amount): string
    {
        return preg_replace('/\.00$/', '', $amount).'$';
    }

    /** Compared as whole cents: two amounts are never told apart by how a float is stored. */
    public static function exceeds(string $amount, string $limit): bool
    {
        return (int) round((float) $amount * 100) > (int) round((float) $limit * 100);
    }
}
