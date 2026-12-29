<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Enums\EvaluationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Which of the caller's lists (evaluation design §14), and how it is narrowed. */
class EvaluationsIndexRequest extends FormRequest
{
    public const TO_ENTER = 'to_enter';

    public const HR_ENTRY = 'hr_entry';

    public const AWAITING_ME = 'awaiting_me';

    public const UNIT = 'unit';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'view'        => ['required', Rule::in([self::TO_ENTER, self::HR_ENTRY, self::AWAITING_ME, self::UNIT])],
            'state'       => ['sometimes', Rule::in(['open', 'submitted'])],
            'status'      => ['sometimes', 'nullable', Rule::enum(EvaluationStatus::class)],
            'cycle_id'    => ['sometimes', 'nullable', 'integer'],
            'division_id' => ['sometimes', 'nullable', 'integer'],
            'search'      => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['view' => 'القائمة', 'state' => 'الحالة', 'status' => 'الحالة', 'cycle_id' => 'الدورة', 'division_id' => 'الإدارة', 'search' => 'البحث'];
    }
}
