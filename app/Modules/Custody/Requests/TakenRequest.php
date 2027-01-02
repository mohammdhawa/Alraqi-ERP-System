<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use Illuminate\Foundation\Http\FormRequest;

/** «نُفّذ»: the day an approved deduction was taken. */
class TakenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return ['taken_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.app(AttendanceCalendar::class)->today()]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['taken_on.before_or_equal' => 'يوم التنفيذ لا يكون بعد اليوم.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['taken_on' => 'يوم التنفيذ'];
    }
}
