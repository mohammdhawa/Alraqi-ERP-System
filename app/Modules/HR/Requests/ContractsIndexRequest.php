<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\ContractState;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of the contracts page (contracts design §10.1). */
class ContractsIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'state'         => ['sometimes', 'nullable', Rule::enum(ContractState::class)],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'kind'          => ['sometimes', 'nullable', Rule::enum(ContractKind::class)],
            'without_copy'  => ['sometimes', 'nullable', 'boolean'],
            'search'        => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'state'         => 'الحالة',
            'department_id' => 'الوحدة',
            'kind'          => 'نوع العقد',
            'without_copy'  => 'بلا نسخة موقعة',
            'search'        => 'البحث',
        ];
    }
}
