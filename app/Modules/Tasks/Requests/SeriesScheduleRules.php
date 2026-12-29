<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Tasks\Enums\TaskFrequency;
use Illuminate\Validation\Rule;

/**
 * A series' schedule (tasks design §8): weekly on a weekday (0 الأحد … 6
 * السبت) or monthly on a day (1–31, its last day in a shorter month). Daily
 * is refused (T15). Shared by creating and editing a series.
 */
final class SeriesScheduleRules
{
    /**
     * @param  array<int, string>  $frequency  the frequency's presence rule
     * @return array<string, mixed>
     */
    public static function rules(array $frequency): array
    {
        return [
            'frequency'    => [...$frequency, 'integer', Rule::enum(TaskFrequency::class)],
            'weekday'      => ['nullable', 'integer', 'between:0,6', 'required_if:frequency,1', 'prohibited_if:frequency,2'],
            'day_of_month' => ['nullable', 'integer', 'between:1,31', 'required_if:frequency,2', 'prohibited_if:frequency,1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'frequency.required'         => 'التكرار أسبوعي أو شهري فقط.',
            'frequency.integer'          => 'التكرار أسبوعي أو شهري فقط.',
            'frequency.enum'             => 'التكرار أسبوعي أو شهري فقط.',
            'weekday.required_if'        => 'حدد يوم الأسبوع.',
            'weekday.integer'            => 'يوم الأسبوع غير صالح.',
            'weekday.between'            => 'يوم الأسبوع غير صالح.',
            'weekday.prohibited_if'      => 'لا يُحدد يوم الأسبوع لتكرار شهري.',
            'day_of_month.required_if'   => 'حدد يوم الشهر.',
            'day_of_month.integer'       => 'يوم الشهر بين 1 و31.',
            'day_of_month.between'       => 'يوم الشهر بين 1 و31.',
            'day_of_month.prohibited_if' => 'لا يُحدد يوم الشهر لتكرار أسبوعي.',
        ];
    }
}
