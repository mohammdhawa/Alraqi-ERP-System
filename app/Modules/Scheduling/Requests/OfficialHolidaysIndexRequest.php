<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The holiday calendar (tasks design §10): a range, by default this year. */
class OfficialHolidaysIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from'     => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to'       => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['from' => 'من تاريخ', 'to' => 'إلى تاريخ'];
    }
}
