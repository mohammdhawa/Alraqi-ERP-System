<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Validation\Rule;

/** The units a cycle covers: live ones, none meaning the whole company. */
final class CycleUnitRules
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(string $presence): array
    {
        return [
            'department_ids'   => [$presence, 'array', 'max:200'],
            'department_ids.*' => ['integer', 'distinct', Rule::exists('departments', 'id')->whereNull('deleted_at')],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['department_ids.*.exists' => 'إحدى الوحدات المحددة غير موجودة.'];
    }
}
