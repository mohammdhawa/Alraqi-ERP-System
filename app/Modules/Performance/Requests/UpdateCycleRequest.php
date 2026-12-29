<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Changing which units a cycle covers; its quarter never changes. */
class UpdateCycleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return CycleUnitRules::rules('present');
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return CycleUnitRules::messages();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['department_ids' => 'الوحدات'];
    }
}
