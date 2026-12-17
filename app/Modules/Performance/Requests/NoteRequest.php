<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Performance\Support\Quarter;
use App\Modules\Tasks\Requests\TaskAttachmentRules;
use Illuminate\Foundation\Http\FormRequest;

/** A dated note, of this quarter or the one before (plan G14), with files as a task's comment takes them. */
class NoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = app(AttendanceCalendar::class)->today();

        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'body'        => ['required', 'string', 'max:2000'],
            'noted_on'    => ['bail', 'required', 'date_format:Y-m-d', 'before_or_equal:'.$today, 'after_or_equal:'.Quarter::of($today)->previous()->startsOn()],
            ...TaskAttachmentRules::rules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'body.required'            => 'اكتب الملاحظة.',
            'noted_on.before_or_equal' => 'لا تُكتب ملاحظة بتاريخ لم يأتِ.',
            'noted_on.after_or_equal'  => 'لا تُكتب ملاحظة إلا عن هذا الربع أو الذي قبله.',
            ...TaskAttachmentRules::messages(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['employee_id' => 'الموظف', 'body' => 'الملاحظة', 'noted_on' => 'تاريخ الملاحظة'];
    }
}
