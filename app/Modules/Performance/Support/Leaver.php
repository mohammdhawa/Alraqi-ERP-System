<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Builder;

/** Whoever no longer works here: their result is approved and kept; nothing is sent and no plan opens (plan H11). */
final class Leaver
{
    public static function is(?Employee $employee, string $today): bool
    {
        return $employee === null || $employee->trashed() || ! $employee->status->isEmployed()
            || ($employee->termination_date !== null && $employee->termination_date->toDateString() < $today);
    }

    /**
     * The same rule, as a query.
     *
     * @param  Builder<Employee>  $employees
     * @return Builder<Employee>
     */
    public static function exclude(Builder $employees, string $today): Builder
    {
        return $employees->employed()->whereNull('deleted_at')
            ->where(static fn (Builder $query) => $query->whereNull('termination_date')->orWhereDate('termination_date', '>=', $today));
    }
}
