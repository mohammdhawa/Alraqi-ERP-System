<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Custody\Enums\ItemCondition;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** One person, a day, and what they are given: available items, or new ones with their cards (custody design §5.1). */
class HandOverRequest extends FormRequest
{
    private const MOST = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'employee_id'         => ['required', 'integer', Rule::exists('employees', 'id')->whereNull('deleted_at')],
            ...HandedOn::rules(),
            'items'               => ['required', 'array', 'list', 'min:1', 'max:'.self::MOST],
            'items.*'             => ['required', 'array'],
            'items.*.item_id'     => ['sometimes', 'nullable', 'integer', 'distinct', Rule::exists('custody_items', 'id')],
            'items.*.item'        => ['sometimes', 'nullable', 'array'],
            ...SaveItemRequest::card('required_with:items.*.item', 'items.*.item.'),
            'items.*.condition'   => ['required', Rule::enum(ItemCondition::class)->only(ItemCondition::handingOver())],
            'items.*.defects'     => ['nullable', 'required_if:items.*.condition,'.ItemCondition::Flawed->value, 'string', 'max:500'],
            'items.*.extras'      => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            HandedOn::check($validator, $this->input('handed_on'), $this->boolean('before_system'));
            foreach ((array) $this->input('items') as $index => $line) {
                if (is_array($line) && filled($line['item_id'] ?? null) === filled($line['item'] ?? null)) {
                    $validator->errors()->add("items.{$index}.item_id", 'اختر غرضاً متاحاً، أو أدخل بطاقة غرض جديد.');
                }
            }
        });
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...HandedOn::messages(),
            'items.required'               => 'أضف غرضاً واحداً على الأقل.',
            'items.*.item_id.distinct'     => 'الغرض نفسه مضاف مرتين.',
            'items.*.defects.required_if'  => 'صف العيوب.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'employee_id'       => 'الموظف',
            'handed_on'         => 'يوم التسليم',
            'items'             => 'الأغراض',
            'items.*.item_id'   => 'الغرض',
            'items.*.condition' => 'الحالة',
            'items.*.defects'   => 'العيوب',
            'items.*.extras'    => 'ما معه',
            ...SaveItemRequest::cardAttributes('items.*.item.'),
        ];
    }

    public function employee(): Employee
    {
        return Employee::query()->findOrFail($this->validated('employee_id'));
    }

    /** Null for «قبل النظام». */
    public function day(): ?string
    {
        return $this->validated('handed_on');
    }
}
