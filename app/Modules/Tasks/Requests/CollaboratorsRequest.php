<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /api/tasks/{task}/collaborators — people to add (§5.4). */
class CollaboratorsRequest extends FormRequest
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
            'employee_ids'   => ['required', 'array', 'min:1', 'max:50'],
            'employee_ids.*' => ['integer', 'distinct', Rule::exists('employees', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'employee_ids.required'   => 'اختر المتعاونين.',
            'employee_ids.array'      => 'المتعاونون غير صالحين.',
            'employee_ids.min'        => 'اختر المتعاونين.',
            'employee_ids.*.distinct' => 'المتعاون مكرر.',
            'employee_ids.*.exists'   => 'المتعاون غير موجود.',
        ];
    }
}
