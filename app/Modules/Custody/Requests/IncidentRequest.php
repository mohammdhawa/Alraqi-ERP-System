<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Custody\Enums\IncidentKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What was lost or damaged, and (PATCH) putting its day, its words and its value right (custody design §7). */
class IncidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $isNew = $this->isMethod('post');
        $presence = $isNew ? ['required'] : ['sometimes', 'required'];

        return [
            'kind'        => $isNew ? ['required', Rule::enum(IncidentKind::class)] : ['prohibited'],
            'happened_on' => [...$presence, 'date_format:Y-m-d', 'before_or_equal:'.app(AttendanceCalendar::class)->today()],
            'details'     => [...$presence, 'string', 'max:1000'],
            'value'       => [...$presence, ...SaveItemRequest::money()],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'kind.prohibited'             => 'لا يُعدَّل الفقدان إلى تلف ولا العكس.',
            'happened_on.before_or_equal' => 'اليوم لا يكون بعد اليوم الحالي.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['kind' => 'ما حدث', 'happened_on' => 'اليوم', 'details' => 'التفاصيل', 'value' => 'القيمة'];
    }
}
