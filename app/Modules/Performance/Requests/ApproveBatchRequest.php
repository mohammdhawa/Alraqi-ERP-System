<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The approval carries the stamp of the batch as it was shown (plan H9). */
class ApproveBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['stamp' => ['required', 'string', 'max:64']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['stamp.required' => 'افتح الدفعة ثم اعتمدها.'];
    }
}
