<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A part's draft, by criterion number: only what could never be a score is
 * refused. Which criteria the part holds is the service's to say, after it
 * has said who may enter it.
 */
class PartRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'scores'                 => ['sometimes', 'array'],
            'scores.*'               => ['array:score,not_available,reason'],
            'scores.*.score'         => ['sometimes', 'nullable', 'integer', 'between:1,5'],
            'scores.*.not_available' => ['sometimes', 'boolean'],
            'scores.*.reason'        => ['sometimes', 'nullable', 'string', 'max:1000'],
            'training_need'          => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'scores.*.score.integer' => 'الدرجة رقم صحيح من 1 إلى 5.',
            'scores.*.score.between' => 'الدرجة رقم صحيح من 1 إلى 5.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'scores' => 'الدرجات', 'scores.*' => 'المعيار', 'scores.*.score' => 'الدرجة', 'scores.*.not_available' => 'غير متاح',
            'scores.*.reason' => 'السبب', 'training_need' => 'الاحتياج التدريبي',
        ];
    }
}
