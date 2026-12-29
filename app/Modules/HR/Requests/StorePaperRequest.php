<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Support\PaperDetails;
use Illuminate\Foundation\Http\FormRequest;

/** HR puts a paper on the record (employee file design §4). */
class StorePaperRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...PaperRules::file(),
            ...PaperRules::details(EmployeeDocumentType::fromHr(), $this->input('type')),
            'replaces_id' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return PaperRules::messages();
    }

    public function details(): PaperDetails
    {
        return PaperDetails::from($this->validated());
    }

    public function replacesId(): ?int
    {
        $id = $this->validated('replaces_id');

        return $id === null ? null : (int) $id;
    }
}
