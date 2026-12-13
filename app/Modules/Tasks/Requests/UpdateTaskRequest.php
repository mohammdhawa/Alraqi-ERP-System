<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Tasks\Enums\TaskPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /api/tasks/{task} — what the assigner may change before the task is
 * done (T17). The due date moves only through an extension (T10).
 */
class UpdateTaskRequest extends FormRequest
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
            'due_date'            => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required'     => 'عنوان المهمة مطلوب.',
            'title.max'          => 'عنوان المهمة لا يزيد على 200 حرف.',
            'description.max'    => 'الوصف لا يزيد على 5000 حرف.',
            'priority.enum'      => 'الأولوية غير صالحة.',
            'due_date.prohibited' => 'يتغير الموعد بطلب تمديد فقط.',
        ];
    }
}
