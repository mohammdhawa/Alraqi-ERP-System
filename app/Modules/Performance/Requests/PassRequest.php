<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A step's approval; the reason is asked of whoever moves on an overdue review (plan H5). */
class PassRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'min:5', 'max:1000']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['reason' => 'السبب'];
    }
}
