<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Support\Quarter;
use Illuminate\Foundation\Http\FormRequest;

/** One employee's notes: of one quarter, or all. */
class NotesIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'year'        => ['required_with:quarter', 'integer', 'between:2020,2100'],
            'quarter'     => ['required_with:year', 'integer', 'between:1,4'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['employee_id' => 'الموظف', 'year' => 'السنة', 'quarter' => 'الربع'];
    }

    public function quarter(): ?Quarter
    {
        return $this->validated('year') === null ? null : new Quarter((int) $this->validated('year'), (int) $this->validated('quarter'));
    }
}
