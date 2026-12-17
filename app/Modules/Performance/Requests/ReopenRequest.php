<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Why a settled evaluation is opened again (evaluation design §11.6). */
class ReopenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:1000']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['reason' => 'السبب'];
    }
}
