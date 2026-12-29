<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Services\Reports\MonthlyBoard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One month of the board, and how it is narrowed (plan R10, R11). */
class MonthlyBoardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'month'         => ['required', 'date_format:Y-m', 'after_or_equal:'.MonthlyBoard::FIRST_MONTH],
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('departments', 'id')],
            'employee_id'   => ['sometimes', 'nullable', 'integer', Rule::exists('employees', 'id')],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['month' => 'الشهر', 'department_id' => 'الوحدة', 'employee_id' => 'الموظف'];
    }
}
