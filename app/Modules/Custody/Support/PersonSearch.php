<?php

declare(strict_types=1);

namespace App\Modules\Custody\Support;

use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Builder;

/** Finding someone by their name or number: every word typed matches a part of one of them. */
final class PersonSearch
{
    /**
     * @param  Builder<Employee>  $people
     * @return Builder<Employee>
     */
    public static function apply(Builder $people, ?string $typed): Builder
    {
        foreach (preg_split('/\s+/u', trim(mb_substr((string) $typed, 0, 100)), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $people->matchingPeople(['search' => $word]);
        }

        return $people;
    }
}
