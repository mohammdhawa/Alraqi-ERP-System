<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The last day the form is asking the handover list for (end-of-service design §13). */
class SeparationFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['last_day' => ['sometimes', 'nullable', 'date_format:Y-m-d']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['last_day.date_format' => 'آخر يوم عمل غير صالح.'];
    }
}
