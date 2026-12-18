<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A report's period and filters (evaluation design §13; plan R4, R11). */
class ReportRequest extends FormRequest
{
    /** At most five years side by side. */
    private const MOST_YEARS = 5;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $employee = ['nullable', 'integer', Rule::exists('employees', 'id')];
        $unit = ['nullable', 'integer', Rule::exists('departments', 'id')];

        if ($this->route('report') === 'periods') {
            return [
                'from_year'     => ['required', 'integer', 'between:2026,2100'],
                'to_year'       => ['required', 'integer', 'between:2026,2100', 'gte:from_year', $this->atMostFiveYears(...)],
                'employee_id'   => ['required_without:department_id', ...$employee],
                'department_id' => ['prohibits:employee_id', ...$unit],
            ];
        }

        return [
            'year'          => ['required', 'integer', 'between:2026,2100'],
            'quarter'       => ['sometimes', 'nullable', 'integer', 'between:1,4'],
            'employee_id'   => [$this->route('report') === 'individual' ? 'required' : 'sometimes', ...$employee],
            'department_id' => ['sometimes', ...$unit],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['year' => 'السنة', 'quarter' => 'الربع', 'from_year' => 'من سنة', 'to_year' => 'إلى سنة', 'employee_id' => 'الموظف', 'department_id' => 'الوحدة'];
    }

    private function atMostFiveYears(string $attribute, mixed $value, Closure $fail): void
    {
        if ((int) $value - $this->integer('from_year') >= self::MOST_YEARS) {
            $fail('لا تزيد الفترة على خمس سنوات.');
        }
    }
}
