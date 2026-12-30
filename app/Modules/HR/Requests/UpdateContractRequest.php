<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Support\ContractDetails;
use Illuminate\Foundation\Http\FormRequest;

/**
 * HR corrects a contract (contracts design §4.2). What is not sent keeps its
 * value, and the whole is checked together.
 */
class UpdateContractRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $contract = $this->route('contract');

        if ($contract instanceof EmployeeContract) {
            $this->merge(ContractDetails::completed($this->only(['kind', 'starts_on', 'ends_on', 'note']), $contract));
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ContractRules::details($this->input('kind'));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ContractRules::messages();
    }

    public function details(): ContractDetails
    {
        return ContractDetails::from($this->validated());
    }
}
