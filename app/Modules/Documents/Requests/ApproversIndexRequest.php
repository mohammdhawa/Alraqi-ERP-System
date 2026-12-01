<?php

declare(strict_types=1);

namespace App\Modules\Documents\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/documents/approvers. Whether the caller may name approvers at all
 * is the controller's, so its refusal has sending's own words.
 */
class ApproversIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'search.string' => 'نص البحث غير صالح.',
            'search.max'    => 'نص البحث لا يزيد على 200 حرف.',
        ];
    }

    public function search(): ?string
    {
        $search = trim((string) $this->validated('search'));

        return $search === '' ? null : $search;
    }
}
