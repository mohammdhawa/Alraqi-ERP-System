<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Tasks\Enums\TaskPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /api/tasks/series/{series} — what may change for the occurrences not
 * generated yet (§8). The assignee never changes (owner, Q10), nor the start
 * (E7). An end before the start is the service's to refuse.
 */
class UpdateSeriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title'               => ['sometimes', 'required', 'string', 'max:200'],
            'description'         => ['sometimes', 'nullable', 'string', 'max:5000'],
            'priority'            => ['sometimes', 'integer', Rule::enum(TaskPriority::class)],
            'requires_attachment' => ['sometimes', 'boolean'],
            'collaborator_ids'    => ['sometimes', 'array', 'max:50'],
            'collaborator_ids.*'  => ['integer', 'distinct', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            ...SeriesScheduleRules::rules(['required_with:weekday,day_of_month']),
            'ends_on'             => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.app(AttendanceCalendar::class)->today()],
            'assignee_id'         => ['prohibited'],
            'starts_on'           => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required'              => 'عنوان المهمة مطلوب.',
            'title.max'                   => 'عنوان المهمة لا يزيد على 200 حرف.',
            'description.max'             => 'الوصف لا يزيد على 5000 حرف.',
            'priority.enum'               => 'الأولوية غير صالحة.',
            'collaborator_ids.array'      => 'المتعاونون غير صالحين.',
            'collaborator_ids.*.distinct' => 'المتعاون مكرر.',
            'collaborator_ids.*.exists'   => 'المتعاون غير موجود.',
            ...SeriesScheduleRules::messages(),
            'frequency.required_with'     => 'حدد التكرار مع يوم الأسبوع أو يوم الشهر.',
            'ends_on.date_format'         => 'التاريخ يجب أن يكون بصيغة YYYY-MM-DD.',
            'ends_on.after_or_equal'      => 'لا يكون تاريخ الانتهاء قبل اليوم.',
            'assignee_id.prohibited'      => 'لا يتغير المنفّذ؛ أوقف التكرار وأنشئ غيره.',
            'starts_on.prohibited'        => 'لا يتغير تاريخ البدء.',
        ];
    }
}
