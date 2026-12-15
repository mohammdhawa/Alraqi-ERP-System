<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/tasks/collaborators/search — two characters at least (Q18): the
 * company's people are found by name, never listed whole.
 */
class CollaboratorSearchRequest extends FormRequest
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
        return ['search' => ['required', 'string', 'min:2', 'max:100']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'search.required' => 'اكتب حرفين على الأقل للبحث.',
            'search.string'   => 'اكتب حرفين على الأقل للبحث.',
            'search.min'      => 'اكتب حرفين على الأقل للبحث.',
            'search.max'      => 'نص البحث لا يزيد على 100 حرف.',
        ];
    }
}
