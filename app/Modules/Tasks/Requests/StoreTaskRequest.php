<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Tasks\Enums\TaskPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/tasks (tasks design §5.1, §13). Who may assign to whom is the
 * service's (§4): this checks the shape. A due date is a company date, today
 * or later (plan D1).
 */
class StoreTaskRequest extends FormRequest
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
            'title'               => ['required', 'string', 'max:200'],
            'description'         => ['nullable', 'string', 'max:5000'],
            'priority'            => ['sometimes', 'integer', Rule::enum(TaskPriority::class)],
            'assignee_id'         => ['required', 'integer', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            'due_date'            => ['required', 'date_format:Y-m-d', 'after_or_equal:'.app(AttendanceCalendar::class)->today()],
            'requires_attachment' => ['sometimes', 'boolean'],
            'collaborator_ids'    => ['sometimes', 'array', 'max:50'],
            'collaborator_ids.*'  => ['integer', 'distinct', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            ...TaskAttachmentRules::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required'             => 'عنوان المهمة مطلوب.',
            'title.max'                  => 'عنوان المهمة لا يزيد على 200 حرف.',
            'description.max'            => 'الوصف لا يزيد على 5000 حرف.',
            'priority.enum'              => 'الأولوية غير صالحة.',
            'assignee_id.required'       => 'حدد المنفّذ.',
            'assignee_id.exists'         => 'المنفّذ غير موجود.',
            'due_date.required'          => 'الموعد مطلوب.',
            'due_date.date_format'       => 'الموعد يجب أن يكون تاريخاً بصيغة YYYY-MM-DD.',
            'due_date.after_or_equal'    => 'لا يمكن أن يكون الموعد قبل اليوم.',
            'collaborator_ids.array'     => 'المتعاونون غير صالحين.',
            'collaborator_ids.*.distinct' => 'المتعاون مكرر.',
            'collaborator_ids.*.exists'  => 'المتعاون غير موجود.',
            ...TaskAttachmentRules::messages(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title'               => 'العنوان',
            'description'         => 'الوصف',
            'priority'            => 'الأولوية',
            'assignee_id'         => 'المنفّذ',
            'due_date'            => 'الموعد',
            'requires_attachment' => 'إلزامية المرفق',
            'collaborator_ids'    => 'المتعاونون',
        ];
    }
}
