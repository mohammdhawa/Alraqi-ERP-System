<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\EmployeeDocumentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The review list's filters (employee file design §10). */
class PaperUploadsIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'type'          => ['sometimes', 'nullable', Rule::enum(EmployeeDocumentType::class)],
            'employee_id'   => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['department_id' => 'الوحدة', 'type' => 'نوع الورقة', 'employee_id' => 'الموظف'];
    }
}
