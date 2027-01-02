<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** An act that needs its reason and nothing else: retiring, cancelling, objecting, «بلا حسم». */
class ReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['reason' => 'السبب'];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
