<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/tasks/{task}/submissions — a note and files (T18). Whether a file
 * is required is the task's, so the service checks it.
 */
class SubmitTaskRequest extends FormRequest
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
            'note' => ['nullable', 'string', 'max:5000'],
            ...TaskAttachmentRules::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.max' => 'الملاحظة لا تزيد على 5000 حرف.',
            ...TaskAttachmentRules::messages(),
        ];
    }
}
