<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\RenewalAdvice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The manager's opinion; against renewing, it says why (contracts design §7). */
class RenewalAdviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'advice' => ['required', Rule::enum(RenewalAdvice::class)],
            'note'   => ['nullable', 'required_if:advice,'.RenewalAdvice::DoNotRenew->value, 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'advice.required'  => 'اختر رأيك.',
            'advice.enum'      => 'اختر رأيك.',
            'note.required_if' => 'اكتب لماذا لا تنصح بالتجديد.',
            'note.max'         => 'الملاحظة طويلة.',
        ];
    }

    public function advice(): RenewalAdvice
    {
        return RenewalAdvice::from((int) $this->validated('advice'));
    }
}
