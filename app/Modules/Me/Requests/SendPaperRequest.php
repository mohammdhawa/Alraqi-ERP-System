<?php

declare(strict_types=1);

namespace App\Modules\Me\Requests;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Requests\PaperRules;
use App\Modules\HR\Support\PaperDetails;
use Illuminate\Foundation\Http\FormRequest;

/** An employee sends a paper of theirs (employee file design §4, §5). */
class SendPaperRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...PaperRules::file(), ...PaperRules::details(EmployeeDocumentType::fromEmployee(), $this->input('type'))];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [...PaperRules::messages(), 'type.in' => 'هذه الورقة تضيفها الموارد البشرية.'];
    }

    public function details(): PaperDetails
    {
        return PaperDetails::from($this->validated());
    }
}
