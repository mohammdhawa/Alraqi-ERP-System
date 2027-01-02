<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Custody\Enums\CustodyTab;
use App\Modules\Custody\Enums\ItemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The tab and the filters of the custody page, and of its file (custody design §12). */
class CustodyIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'tab'           => ['sometimes', 'nullable', Rule::enum(CustodyTab::class)],
            'type'          => ['sometimes', 'nullable', Rule::enum(ItemType::class)],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'search'        => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['tab' => 'التبويب', 'type' => 'النوع', 'department_id' => 'الوحدة', 'search' => 'البحث'];
    }

    public function tab(): CustodyTab
    {
        return CustodyTab::from($this->validated('tab') ?? CustodyTab::WithEmployees->value);
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return array_diff_key($this->validated(), ['tab' => 1]);
    }
}
