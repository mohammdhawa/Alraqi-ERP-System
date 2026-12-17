<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Why the employee asks for another look (evaluation design §11.3). */
class AskReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:10', 'max:2000']];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['reason' => 'السبب'];
    }
}
