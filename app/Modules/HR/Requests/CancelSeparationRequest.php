<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Services\EmployeeSeparations;
use Illuminate\Foundation\Http\FormRequest;

/** HR cancels someone's leaving before it is closed (end-of-service design §4.2). */
class CancelSeparationRequest extends FormRequest
{
    public function authorize(EmployeeSeparations $separations): bool
    {
        // Before the reason is judged: one's own is not found, with a reason or without.
        $separations->reach($this->route('separation'), $this->user());

        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:3', 'max:500']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => 'اكتب سبب الإلغاء.',
            'reason.min'      => 'اكتب سبب الإلغاء.',
            'reason.max'      => 'السبب طويل.',
        ];
    }
}
