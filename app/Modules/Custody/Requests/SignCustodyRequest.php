<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Documents\Requests\Concerns\ConfirmsTheCaller;
use Illuminate\Foundation\Http\FormRequest;

/** POST /api/me/custody/sign: what is signed for, each with the `version` it was shown at, and the confirmation. */
class SignCustodyRequest extends FormRequest
{
    use ConfirmsTheCaller;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'items'           => ['required', 'array', 'list', 'min:1', 'max:100'],
            'items.*.id'      => ['required', 'integer', 'distinct'],
            'items.*.version' => ['required', 'string', 'max:64'],
            ...$this->confirmationRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['items.required' => 'اختر ما تستلمه.', ...$this->confirmationMessages()];
    }

    /** @return array<int, string> by handover */
    public function versions(): array
    {
        return array_column($this->validated('items'), 'version', 'id');
    }
}
