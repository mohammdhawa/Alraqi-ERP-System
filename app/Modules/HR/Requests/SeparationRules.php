<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\SeparationReason;
use Illuminate\Validation\Rule;

/**
 * What is said of a leaving (end-of-service design §4.1). What depends on the
 * person, their hire date and their unit, `EmployeeSeparations` checks under
 * its lock.
 */
final class SeparationRules
{
    /** @return array<string, array<int, mixed>> */
    public static function details(mixed $reason): array
    {
        $asks = is_numeric($reason) ? SeparationReason::tryFrom((int) $reason)?->asks() : null;

        return [
            'reason'      => ['required', Rule::enum(SeparationReason::class)],
            'company'     => [$asks === 'company' ? 'required' : 'nullable', 'string', 'max:150'],
            'explanation' => [$asks === 'explanation' ? 'required' : 'nullable', 'string', 'max:500'],
            'last_day'    => ['required', 'date_format:Y-m-d'],
            'note'        => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public static function unit(): array
    {
        return [
            'next_manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            'leave_vacant'    => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'reason.required'         => 'سبب إنهاء الخدمة مطلوب.',
            'reason.enum'             => 'سبب إنهاء الخدمة غير معروف.',
            'company.required'        => 'اسم الشركة التي يُنقل إليها مطلوب.',
            'company.max'             => 'اسم الشركة طويل.',
            'explanation.required'    => 'اكتب السبب.',
            'explanation.max'         => 'السبب طويل.',
            'last_day.required'       => 'آخر يوم عمل مطلوب.',
            'last_day.date_format'    => 'آخر يوم عمل غير صالح.',
            'note.max'                => 'الملاحظة طويلة.',
            'next_manager_id.exists'  => 'المدير الجديد غير موجود.',
            'next_manager_id.integer' => 'المدير الجديد غير صالح.',
            'leave_vacant.boolean'    => 'خيار الوحدة غير صالح.',
        ];
    }
}
