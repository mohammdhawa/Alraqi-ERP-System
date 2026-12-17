<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Enums\EvaluationPart;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Which parts go back for correction, and why (evaluation design §9.4). */
class ReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'parts'   => ['required', 'array', 'min:1', 'max:2'],
            'parts.*' => ['distinct', Rule::in(array_map(static fn (EvaluationPart $part): string => $part->key(), EvaluationPart::cases()))],
            'reason'  => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /** @return array<int, EvaluationPart> */
    public function parts(): array
    {
        return array_map(EvaluationPart::fromKey(...), $this->validated('parts'));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['parts' => 'الأجزاء', 'parts.*' => 'الجزء', 'reason' => 'السبب'];
    }
}
