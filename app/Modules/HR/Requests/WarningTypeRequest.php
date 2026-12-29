<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\WarningCriterion;
use App\Modules\HR\Models\WarningType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Adding or editing a warning type. Names are unique among the live types. */
class WarningTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';
        $type = $this->route('warningType');

        return [
            'name' => [$required, 'string', 'max:100',
                Rule::unique('warning_types', 'name')->whereNull('deleted_at')->ignore($type instanceof WarningType ? $type->id : null)],
            'criterion' => [$required, 'integer', Rule::enum(WarningCriterion::class)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.unique' => 'يوجد نوع إنذار بهذا الاسم.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'اسم النوع', 'criterion' => 'المعيار', 'is_active' => 'حالة النوع'];
    }
}
