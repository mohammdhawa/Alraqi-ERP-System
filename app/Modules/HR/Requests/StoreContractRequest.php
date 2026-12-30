<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Support\ContractDetails;
use Illuminate\Foundation\Http\FormRequest;

/** HR records a contract, with its signed copy or without (contracts design §4). */
class StoreContractRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...ContractRules::details($this->input('kind')), ...ContractRules::copy()];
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

    public function paperId(): ?int
    {
        $id = $this->validated('employee_document_id');

        return $id === null ? null : (int) $id;
    }
}
