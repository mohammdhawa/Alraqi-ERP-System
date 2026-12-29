<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** What HR's manager asks to be looked at again before confirming. */
class SendBackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['note' => ['required', 'string', 'min:5', 'max:1000']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['note' => 'الملاحظة'];
    }
}
