<?php

declare(strict_types=1);

namespace App\Modules\Requests\Requests;

use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Services\RequestPage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The filters of the requests' page; one's own list reads `state` alone (their design §11). */
class RequestsIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'state'         => ['sometimes', 'nullable', Rule::in(array_keys(RequestPage::STATES))],
            'type_id'       => ['sometimes', 'nullable', 'integer'],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'with_hr'       => ['sometimes', 'nullable', 'boolean'],
            'search'        => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['state' => 'الحالة', 'type_id' => 'النوع', 'department_id' => 'الوحدة', 'with_hr' => 'عند مدير الموارد البشرية', 'search' => 'البحث'];
    }

    public function state(): ?RequestStatus
    {
        return RequestPage::STATES[$this->validated('state') ?? ''] ?? null;
    }
}
