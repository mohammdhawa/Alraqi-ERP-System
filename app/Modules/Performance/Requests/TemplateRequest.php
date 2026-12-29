<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Support\Weights;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Adding a template with its first weights, or changing its name and job
 * titles. Weights change through versions.
 */
class TemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100',
                Rule::unique('performance_templates', 'name')->ignore($this->template()?->id)],
            'job_title_ids'   => ['sometimes', 'array', 'max:500'],
            'job_title_ids.*' => ['integer', 'distinct', Rule::exists('job_titles', 'id')->whereNull('deleted_at')],
            ...($creating ? ['weights' => ['required', 'array']] : []),
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $errors = $validator->errors();
            $titles = (array) $this->input('job_title_ids', []);

            if ($titles !== [] && ! $errors->hasAny(['job_title_ids', 'job_title_ids.*'])) {
                if ($this->template()?->is_default) {
                    $errors->add('job_title_ids', 'القالب العام لكل مسمى ليس له قالب، فلا تُحدَّد له مسميات.');
                } elseif (DB::table('performance_template_job_titles')->whereIn('job_title_id', $titles)
                    ->where('template_id', '!=', $this->template()?->id ?? 0)->exists()) {
                    $errors->add('job_title_ids', 'هذا المسمى في قالب آخر.');
                }
            }

            if ($this->isMethod('POST') && ! $errors->has('weights') && ($violation = Weights::violation($this->input('weights'))) !== null) {
                $errors->add('weights', $violation);
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.unique'            => 'يوجد قالب بهذا الاسم.',
            'job_title_ids.*.exists' => 'أحد المسميات المحددة غير موجود.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'اسم القالب', 'job_title_ids' => 'المسميات الوظيفية', 'weights' => 'الأوزان'];
    }

    private function template(): ?PerformanceTemplate
    {
        $template = $this->route('template');

        return $template instanceof PerformanceTemplate ? $template : null;
    }
}
