<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;

/**
 * POST /api/tasks/series — a task's fields without a due date, plus the
 * schedule, a start (today or later, plan E7) and an optional end.
 */
class StoreSeriesRequest extends StoreTaskRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['due_date']);

        return [
            ...$rules,
            ...SeriesScheduleRules::rules(['required']),
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.app(AttendanceCalendar::class)->today()],
            'ends_on'   => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            ...SeriesScheduleRules::messages(),
            'starts_on.required'       => 'تاريخ البدء مطلوب.',
            'starts_on.date_format'    => 'التاريخ يجب أن يكون بصيغة YYYY-MM-DD.',
            'starts_on.after_or_equal' => 'لا يمكن أن يبدأ التكرار قبل اليوم.',
            'ends_on.date_format'      => 'التاريخ يجب أن يكون بصيغة YYYY-MM-DD.',
            'ends_on.after_or_equal'   => 'تاريخ الانتهاء قبل تاريخ البدء.',
        ];
    }
}
