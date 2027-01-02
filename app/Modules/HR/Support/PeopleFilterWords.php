<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Shared\Export\ExportColumn;
use App\Shared\Support\RowScope;

/**
 * The person filters every list shares (Employee::scopeMatchingPeople), in
 * words, for an exported file's summary.
 *
 * ⚠️ A filter takes any employee's id, so a name is given only within $reach:
 * otherwise the summary would turn numbers into the company's staff list. One
 * out of reach and one that does not exist read the same.
 */
final class PeopleFilterWords
{
    /**
     * @param  array<string, mixed>  $filters  validated
     * @param  RowScope  $reach  the rows the reader's permission for this list covers
     * @param  bool  $underUnits  whether a unit takes in what is under it, as everywhere but the employees list's default
     * @return list<array{0: string, 1: string}>
     */
    public static function of(array $filters, RowScope $reach, bool $underUnits = true): array
    {
        $ids = static fn (string $one, string $many): array => array_values(array_unique(array_map('intval', array_filter([
            ...($filters[$many] ?? []),
            $filters[$one] ?? null,
        ]))));
        $words = [];

        if (($units = $ids('department_id', 'department_ids')) !== []) {
            $names = Department::withTrashed()->whereKey($units)->orderBy('id')->pluck('name')->join('، ');
            $words[] = ['الوحدة', $underUnits ? "{$names} وما تحتها" : $names];
        }
        if (($people = $ids('employee_id', 'employee_ids')) !== []) {
            $names = $reach->applyTo(Employee::withTrashed()->whereKey($people))->orderBy('id')->get()->map(static fn (Employee $one): string => $one->full_name)->all();
            $words[] = ['الموظف', implode('، ', count($names) < count($people) ? [...$names, ExportColumn::WITHHELD] : $names)];
        }
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $words[] = ['البحث', $search];
        }

        return $words;
    }

    /** «من … إلى …», or the one end that was given; null for neither. */
    public static function range(?string $from, ?string $to): ?string
    {
        return match (true) {
            $from !== null && $to !== null => "من {$from} إلى {$to}",
            $from !== null                 => "من {$from}",
            $to !== null                   => "حتى {$to}",
            default                        => null,
        };
    }
}
