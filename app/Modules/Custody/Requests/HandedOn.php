<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use Illuminate\Validation\Validator;

/** The day something was handed over: one up to today, or «قبل النظام», and never both (custody design §10). */
final class HandedOn
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'handed_on'     => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.app(AttendanceCalendar::class)->today()],
            'before_system' => ['sometimes', 'boolean'],
        ];
    }

    public static function check(Validator $validator, mixed $day, bool $beforeSystem): void
    {
        if (filled($day) === $beforeSystem) {
            $validator->errors()->add('handed_on', 'حدّد يوم التسليم، أو اختر «قبل النظام».');
        }
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['handed_on.before_or_equal' => 'يوم التسليم لا يكون بعد اليوم.'];
    }
}
