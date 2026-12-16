<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Support\Weights;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** A template's weights from a quarter on; editing keeps the quarter. */
class TemplateVersionRequest extends FormRequest
{
    use NamesAQuarter;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ($this->isMethod('POST') ? $this->quarterRules() : []) + ['weights' => ['required', 'array']];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $template = $this->route('template');

            if ($this->isMethod('POST') && $template instanceof PerformanceTemplate && $this->quarterIsValid($validator)
                && $template->versions()->whereDate('effective_from', $this->quarter()->startsOn())->exists()) {
                $validator->errors()->add('quarter', 'توجد نسخة تسري من هذا الربع.');
            }

            if (! $validator->errors()->has('weights') && ($violation = Weights::violation($this->input('weights'))) !== null) {
                $validator->errors()->add('weights', $violation);
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['year' => 'السنة', 'quarter' => 'الربع', 'weights' => 'الأوزان'];
    }
}
