<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\EmployeeDocumentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The whole list of papers HR requires (employee file design §6). */
class PaperRequirementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'requirements'                   => ['present', 'array'],
            'requirements.*.type'            => ['required', 'integer', 'distinct', Rule::enum(EmployeeDocumentType::class)],
            'requirements.*.for_everyone'    => ['required', 'boolean'],
            'requirements.*.job_title_ids'   => ['exclude_if:requirements.*.for_everyone,true', 'required', 'array', 'min:1'],
            'requirements.*.job_title_ids.*' => ['integer', 'distinct', Rule::exists('job_titles', 'id')->whereNull('deleted_at')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'requirements.present'                    => 'قائمة الأوراق المطلوبة غير موجودة.',
            'requirements.*.type.distinct'            => 'كل نوع يرد مرة واحدة في القائمة.',
            'requirements.*.type'                     => 'نوع الورقة غير صالح.',
            'requirements.*.for_everyone.required'    => 'حدّد إن كانت الورقة مطلوبة من الجميع.',
            'requirements.*.job_title_ids.required'   => 'اختر مسمى وظيفياً واحداً على الأقل، أو اجعلها للجميع.',
            'requirements.*.job_title_ids.*.exists'   => 'المسمى الوظيفي المحدد غير موجود أو تم حذفه.',
        ];
    }

    /** @return list<array{type: int, for_everyone: bool, job_title_ids: list<int>}> */
    public function lines(): array
    {
        return array_values(array_map(static fn (array $line): array => [
            'type'          => (int) $line['type'],
            'for_everyone'  => filter_var($line['for_everyone'], FILTER_VALIDATE_BOOL),
            'job_title_ids' => array_map(intval(...), $line['job_title_ids'] ?? []),
        ], $this->validated('requirements') ?? []));
    }
}
