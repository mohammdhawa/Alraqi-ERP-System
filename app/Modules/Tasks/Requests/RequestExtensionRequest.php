<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/tasks/{task}/extensions — a later date and a reason (T10).
 * Whether the date is later than the current one is the task's, so the
 * service checks it.
 */
class RequestExtensionRequest extends FormRequest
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
            'requested_due_date' => ['required', 'date_format:Y-m-d'],
            'reason'             => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'requested_due_date.required'    => 'حدد الموعد المطلوب.',
            'requested_due_date.date_format' => 'الموعد يجب أن يكون تاريخاً بصيغة YYYY-MM-DD.',
            'reason.required'                => 'اكتب السبب.',
            'reason.max'                     => 'السبب لا يزيد على 1000 حرف.',
        ];
    }
}
