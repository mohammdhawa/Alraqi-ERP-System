<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** An amount to take; that it is no more than the value is the service's, which reads it under the lock. */
class DeductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['amount' => ['required', ...SaveItemRequest::money()]];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['amount' => 'مبلغ الحسم'];
    }
}
