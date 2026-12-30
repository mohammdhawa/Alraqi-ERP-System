<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The signed copy of a contract already recorded (contracts design §4.3). */
class ContractCopyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = ContractRules::copy();

        return [...$rules, 'file' => ['required_without:employee_document_id', ...$rules['file']]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ContractRules::messages();
    }

    public function paperId(): ?int
    {
        $id = $this->validated('employee_document_id');

        return $id === null ? null : (int) $id;
    }
}
