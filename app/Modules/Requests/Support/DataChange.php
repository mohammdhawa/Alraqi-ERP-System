<?php

declare(strict_types=1);

namespace App\Modules\Requests\Support;

use App\Modules\HR\Enums\Governorate;
use App\Modules\HR\Enums\MaritalStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Requests\EmployeeRequest;
use App\Modules\HR\Support\EmployeeClassificationGuard;
use BackedEnum;

/**
 * What an employee may ask to change in their own record (administrative
 * requests design §5): these fields and no other, the email included.
 *
 * @phpstan-type Changes array<string, array{from: int|string|null, to: int|string|null}>
 */
final class DataChange
{
    /** @var array<string, string> */
    public const FIELDS = [
        'phone'                 => 'الهاتف',
        'phone_secondary'       => 'هاتف آخر',
        'residence_governorate' => 'محافظة الإقامة',
        'address'               => 'العنوان',
        'marital_status'        => 'الحالة الاجتماعية',
        'wives_count'           => 'عدد الزوجات',
        'sons_count'            => 'عدد الأبناء',
        'daughters_count'       => 'عدد البنات',
    ];

    private const TEXTS = ['phone', 'phone_secondary', 'address'];

    /** @return array<string, array<int, mixed>> the employee form's own */
    public static function rules(): array
    {
        return EmployeeRequest::ownDetails();
    }

    /** @return array<string, int|string|null> */
    public static function current(Employee $employee): array
    {
        $values = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $values[$field] = self::value($field, $employee->getAttribute($field));
        }

        return $values;
    }

    /**
     * Only what differs from the record.
     *
     * @param  array<string, mixed>  $sent  already checked by `rules()`
     * @return Changes
     */
    public static function of(Employee $employee, array $sent): array
    {
        $changes = [];
        foreach (self::current($employee) as $field => $from) {
            $to = array_key_exists($field, $sent) ? self::value($field, $sent[$field]) : $from;
            if ($to !== $from) {
                $changes[$field] = ['from' => $from, 'to' => $to];
            }
        }

        // Nobody but a married person has wives on the record.
        $wives = (int) $employee->wives_count;
        if (isset($changes['marital_status']) && $changes['marital_status']['to'] !== MaritalStatus::Married->value && $wives > 0 && ! isset($changes['wives_count'])) {
            $changes['wives_count'] = ['from' => $wives, 'to' => 0];
        }

        return $changes;
    }

    /**
     * Why the record cannot be as asked, in the employee form's own words.
     *
     * @param  Changes  $changes
     */
    public static function refusal(Employee $employee, array $changes): ?string
    {
        $asked = self::apply(clone $employee, $changes);

        return ((new EmployeeClassificationGuard)->violations($asked->getAttributes())[0] ?? null)?->message;
    }

    /**
     * Fills, and leaves the saving to the caller.
     *
     * @param  Changes  $changes
     */
    public static function apply(Employee $employee, array $changes): Employee
    {
        return $employee->fill(array_map(static fn (array $change): int|string|null => $change['to'], array_intersect_key($changes, self::FIELDS)));
    }

    /**
     * @param  Changes  $changes
     */
    public static function summary(array $changes): string
    {
        return implode('، ', array_intersect_key(self::FIELDS, $changes));
    }

    /** @return array{value: int|string|null, label: string|null} */
    public static function shown(string $field, int|string|null $value): array
    {
        return ['value' => $value, 'label' => match (true) {
            $value === null                   => null,
            $field === 'residence_governorate' => Governorate::tryFrom((int) $value)?->label(),
            $field === 'marital_status'       => MaritalStatus::tryFrom((int) $value)?->label(),
            default                           => (string) $value,
        }];
    }

    /** @return array<string, list<array{value: int, label: string}>> */
    public static function options(): array
    {
        return ['governorates' => Governorate::options(), 'marital_statuses' => MaritalStatus::options()];
    }

    private static function value(string $field, mixed $value): int|string|null
    {
        $value = $value instanceof BackedEnum ? $value->value : $value;
        if (in_array($field, self::TEXTS, true)) {
            $value = trim((string) $value);
        }

        return match (true) {
            $value === null || $value === ''        => null,
            in_array($field, self::TEXTS, true)     => $value,
            default                                 => (int) $value,
        };
    }
}
