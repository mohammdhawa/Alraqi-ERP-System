<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Modules\HR\Support\PaperDetails;
use Illuminate\Foundation\Http\FormRequest;

/**
 * HR accepts a paper, correcting its details first if need be (employee file
 * design §5): what is not sent is as the employee wrote it.
 */
class AcceptPaperRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $upload = $this->route('upload');

        if ($upload instanceof EmployeePaperUpload) {
            $this->merge(PaperDetails::completed($this->only(['type', 'title', 'issuer', 'issued_at', 'expires_at']), $upload));
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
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
