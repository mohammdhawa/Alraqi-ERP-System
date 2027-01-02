<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Custody\Enums\ItemCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A return, and (PATCH) putting its condition and note right afterwards (custody design §6). */
class ReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $condition = ['required', Rule::enum(ItemCondition::class)->only(ItemCondition::returning())];
        $words = [
            'defects' => ['sometimes', 'nullable', 'string', 'max:500'],
            'note'    => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];

        return $this->isMethod('post')
            ? [
                'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.app(AttendanceCalendar::class)->today()],
                'condition'   => $condition,
                'retire'      => ['sometimes', 'boolean'],
                ...$words,
            ]
            : ['returned_on' => ['prohibited'], 'condition' => ['sometimes', ...$condition], ...$words];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'returned_on.before_or_equal' => 'يوم الإعادة لا يكون بعد اليوم.',
            'returned_on.prohibited'      => 'لا يُعدَّل يوم الإعادة.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['returned_on' => 'يوم الإعادة', 'condition' => 'الحالة', 'defects' => 'العيوب', 'note' => 'الملاحظة', 'retire' => 'خارج الاستعمال'];
    }
}
