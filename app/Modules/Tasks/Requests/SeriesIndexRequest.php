<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Tasks\Services\TaskSeriesService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /api/tasks/series — the series the caller sees, filtered. */
class SeriesIndexRequest extends FormRequest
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
            'view'        => ['sometimes', 'string', Rule::in(TaskSeriesService::VIEWS)],
            'state'       => ['sometimes', 'string', Rule::in(TaskSeriesService::STATES)],
            'assignee_id' => ['sometimes', 'integer'],
            'per_page'    => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'view.in'  => 'طريقة العرض غير صالحة.',
            'state.in' => 'الحالة غير صالحة.',
        ];
    }
}
