<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Services\PaperStatusList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of who is missing what (employee file design §10). */
class PaperStatusRequest extends FormRequest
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
            'state'         => ['sometimes', 'nullable', Rule::in(PaperStatusList::KINDS)],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['department_id' => 'الوحدة', 'type' => 'نوع الورقة', 'state' => 'الحالة'];
    }
}
