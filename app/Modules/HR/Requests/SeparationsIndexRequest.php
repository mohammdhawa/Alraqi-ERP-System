<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Services\SeparationPage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of the end-of-service page (its design §12). */
class SeparationsIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'state'         => ['sometimes', 'nullable', Rule::in(array_keys(SeparationPage::STATES))],
            'reason'        => ['sometimes', 'nullable', Rule::enum(SeparationReason::class)],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'from'          => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to'            => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'search'        => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'state'         => 'الحالة',
            'reason'        => 'السبب',
            'department_id' => 'الوحدة',
            'from'          => 'من تاريخ',
            'to'            => 'إلى تاريخ',
            'search'        => 'البحث',
        ];
    }
}
