<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters a list may offer its caller: only what they have in it. HR's grid for now. */
class EvaluationFiltersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'view'     => ['required', Rule::in([EvaluationsIndexRequest::HR_ENTRY])],
            'cycle_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['view' => 'القائمة', 'cycle_id' => 'الدورة'];
    }
}
