<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /api/tasks/{task}/comments — text, and files from any party (Q6). */
class CommentRequest extends FormRequest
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
            'body' => ['required', 'string', 'max:5000'],
            ...TaskAttachmentRules::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.required' => 'اكتب التعليق.',
            'body.string'   => 'اكتب التعليق.',
            'body.max'      => 'التعليق لا يزيد على 5000 حرف.',
            ...TaskAttachmentRules::messages(),
        ];
    }
}
