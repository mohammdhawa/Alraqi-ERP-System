<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Models\PerformanceCycle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Opening a quarter's cycle. A future quarter may be opened ahead. */
class StoreCycleRequest extends FormRequest
{
    use NamesAQuarter;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return $this->quarterRules() + CycleUnitRules::rules('sometimes');
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->quarterIsValid($validator)
                && PerformanceCycle::query()->whereDate('starts_on', $this->quarter()->startsOn())->exists()) {
                $validator->errors()->add('quarter', 'توجد دورة لهذا الربع.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return CycleUnitRules::messages();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['year' => 'السنة', 'quarter' => 'الربع', 'department_ids' => 'الوحدات'];
    }
}
