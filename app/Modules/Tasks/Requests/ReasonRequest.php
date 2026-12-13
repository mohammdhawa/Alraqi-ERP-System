<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A required reason: cancelling a task, returning a submission (§6). */
class ReasonRequest extends FormRequest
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
        return ['reason' => ['required', 'string', 'max:1000']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'اكتب السبب.',
            'reason.string'   => 'اكتب السبب.',
            'reason.max'      => 'السبب لا يزيد على 1000 حرف.',
        ];
    }
}
