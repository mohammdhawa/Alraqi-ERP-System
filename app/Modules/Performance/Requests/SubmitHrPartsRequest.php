<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A page of HR's grid, submitted together. Whether each may be is said one by one. */
class SubmitHrPartsRequest extends FormRequest
{
    public const MAX = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'evaluation_ids'   => ['required', 'array', 'min:1', 'max:'.self::MAX],
            'evaluation_ids.*' => ['required', 'integer', 'distinct'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['evaluation_ids' => 'التقييمات', 'evaluation_ids.*' => 'التقييم'];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_values(array_map(intval(...), $this->validated('evaluation_ids')));
    }
}
