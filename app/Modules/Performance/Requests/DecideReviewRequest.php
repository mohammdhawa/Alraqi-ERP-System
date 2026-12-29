<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The decision on a review request: uphold, or scores by part and criterion,
 * each with a reason. «غير متاح» is not among the choices (plan H15).
 */
class DecideReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'change'            => ['required', 'boolean'],
            'reason'            => ['required', 'string', 'min:5', 'max:2000'],
            'scores'            => ['sometimes', 'array:manager,hr'],
            'scores.*'          => ['array'],
            'scores.*.*'        => ['array:score,reason'],
            'scores.*.*.score'  => ['required', 'integer', 'between:1,5'],
            'scores.*.*.reason' => ['required', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'scores.*.*.array'         => 'أدخل درجة من 1 إلى 5 مع سببها.',
            'scores.*.*.score.integer' => 'الدرجة رقم صحيح من 1 إلى 5.',
            'scores.*.*.score.between' => 'الدرجة رقم صحيح من 1 إلى 5.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'change' => 'القرار', 'reason' => 'السبب', 'scores' => 'الدرجات', 'scores.*' => 'الجزء', 'scores.*.*' => 'المعيار',
            'scores.*.*.score' => 'الدرجة', 'scores.*.*.reason' => 'سبب الدرجة',
        ];
    }
}
