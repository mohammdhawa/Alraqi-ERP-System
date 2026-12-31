<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Support\SeparationDetails;
use Illuminate\Foundation\Http\FormRequest;

/** HR records that someone is leaving, or completes one who left (end-of-service design §4.1, §11). */
class StoreSeparationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...SeparationRules::details($this->input('reason')), ...SeparationRules::unit()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return SeparationRules::messages();
    }

    public function details(): SeparationDetails
    {
        return SeparationDetails::from($this->validated());
    }
}
