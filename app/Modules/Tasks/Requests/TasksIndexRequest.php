<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Services\TaskQueries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/tasks — the views and filters of tasks design §13 (plan D8 adds
 * `to_review`; piece 5's Q19, `state` and `search`). Every filter only narrows what the caller may see.
 */
class TasksIndexRequest extends FormRequest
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
            'view'          => ['sometimes', 'string', Rule::in(TaskQueries::VIEWS)],
            'state'         => ['sometimes', 'string', Rule::in(TaskQueries::STATES)],
            'status'        => ['sometimes', 'integer', Rule::enum(TaskStatus::class)],
            'search'        => ['sometimes', 'nullable', 'string', 'max:200'],
            'due_from'      => ['sometimes', 'date_format:Y-m-d'],
            'due_to'        => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:due_from'],
            'department_id' => ['sometimes', 'integer'],
            'assignee_id'   => ['sometimes', 'integer'],
            'series_id'     => ['sometimes', 'integer'],
            'per_page'      => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'view.in'                => 'طريقة العرض غير صالحة.',
            'state.in'               => 'الحالة غير صالحة.',
            'search.max'             => 'نص البحث لا يزيد على 200 حرف.',
            'status.enum'            => 'الحالة غير صالحة.',
            'due_from.date_format'   => 'التاريخ يجب أن يكون بصيغة YYYY-MM-DD.',
            'due_to.date_format'     => 'التاريخ يجب أن يكون بصيغة YYYY-MM-DD.',
            'due_to.after_or_equal'  => 'نهاية الفترة قبل بدايتها.',
        ];
    }
}
