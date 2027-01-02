<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Custody\Enums\ItemCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Only what is sent changes (plan K3). Whether defects are said is the service's: the condition may not be sent. */
class CorrectHandoverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...HandedOn::rules(),
            'condition' => ['sometimes', 'required', Rule::enum(ItemCondition::class)->only(ItemCondition::handingOver())],
            'defects'   => ['sometimes', 'nullable', 'string', 'max:500'],
            'extras'    => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->has('handed_on') || $this->has('before_system')) {
                HandedOn::check($validator, $this->input('handed_on'), $this->boolean('before_system'));
            }
        });
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return HandedOn::messages();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['handed_on' => 'يوم التسليم', 'condition' => 'الحالة', 'defects' => 'العيوب', 'extras' => 'ما معه'];
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        $changes = $this->safe()->except('before_system');

        return $this->boolean('before_system') ? [...$changes, 'handed_on' => null] : $changes;
    }
}
