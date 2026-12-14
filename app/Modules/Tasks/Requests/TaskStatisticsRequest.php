<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

use App\Modules\Attendance\Requests\Concerns\ReportsOnPeople;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * GET /api/tasks/statistics — the attendance reports' range and people
 * filters (plan F9): `from` and `to`, or `month` (+ `year`); at most 92 days,
 * a quarter; employees, units with their subtree, a name or staff number.
 */
class TaskStatisticsRequest extends FormRequest
{
    use ReportsOnPeople;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalisePeople();
        $this->expandMonth();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...$this->rangeRules(), ...$this->peopleRules()];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $validator) => $this->capRange($validator));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->sharedMessages();
    }
}
