<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Support\PaperDetails;
use Illuminate\Foundation\Http\FormRequest;

/**
 * HR corrects a paper's details (employee file design §4.1). What is not sent
 * keeps its value, and the whole is checked together.
 */
class UpdatePaperRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $paper = $this->route('document');

        if ($paper instanceof EmployeeDocument) {
            $this->merge(PaperDetails::completed($this->only(['type', 'title', 'issuer', 'issued_at', 'expires_at']), $paper));
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        // Its own type stays allowed: a paper not managed here is refused by the service, with its reason.
        $paper = $this->route('document');
        $own = $paper instanceof EmployeeDocument ? [$paper->type] : [];

        return PaperRules::details([...EmployeeDocumentType::fromHr(), ...$own], $this->input('type'));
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
}
