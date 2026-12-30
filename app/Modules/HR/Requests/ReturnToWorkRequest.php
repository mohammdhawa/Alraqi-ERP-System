<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeResource;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Someone who left is back at work (end-of-service design §10). What is left out stays as it was. */
class ReturnToWorkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'returns_on'           => ['required', 'date_format:Y-m-d'],
            'department_id'        => ['required', 'integer', Rule::exists('departments', 'id')->whereNull('deleted_at')],
            'job_title_id'         => ['sometimes', 'nullable', 'integer', Rule::exists('job_titles', 'id')->whereNull('deleted_at')],
            'organizational_grade' => $this->mayWriteGrade() ? ['sometimes', 'nullable', 'integer', 'between:1,5'] : ['missing'],
            'employment_type'      => ['sometimes', 'nullable', 'integer', Rule::enum(EmploymentType::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'returns_on.required'          => 'تاريخ العودة مطلوب.',
            'returns_on.date_format'       => 'تاريخ العودة غير صالح.',
            'department_id.required'       => 'الوحدة التنظيمية مطلوبة.',
            'department_id.exists'         => 'الوحدة التنظيمية المحددة غير موجودة أو تم حذفها.',
            'job_title_id.exists'          => 'المسمى الوظيفي المحدد غير موجود أو تم حذفه.',
            'organizational_grade.between' => 'السوية التنظيمية يجب أن تكون بين 1 و 5.',
            'organizational_grade.missing' => 'لا تملك صلاحية تعديل حقول الرواتب ومعاييرها.',
            'employment_type.enum'         => 'نوع التوظيف المحدد غير معرّف.',
        ];
    }

    /** @return array<string, mixed> */
    public function place(): array
    {
        return $this->safe()->except('returns_on');
    }

    /** The unit they come back to is inside the caller's reach, as the one they left is. */
    protected function passedValidation(): void
    {
        Gate::forUser($this->user())->authorize('placeIn', [Employee::class, (int) $this->validated('department_id'), EmployeeSeparations::PERMISSION]);
    }

    /** Pay, in both the unit they left and the one they come back to, as on the employee form. */
    private function mayWriteGrade(): bool
    {
        $scope = RequestRowScopes::for(request(), EmployeeResource::VIEW_SALARY);
        $left = $this->route('employee')->department_id;
        $sent = $this->input('department_id');

        return $scope->covers($left === null ? null : (int) $left) && $scope->covers(is_numeric($sent) ? (int) $sent : null);
    }
}
