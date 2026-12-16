<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** More time for entry: `department_id` is a division of the cycle, or nothing for all. */
class ExtendEntryRequest extends FormRequest
{
    /**
     * Nothing shortens a deadline (plan F11), so a mistyped year would leave a
     * division's entry open for good. More time is another extension.
     */
    private const MAX_DAYS = 60;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $today = app(AttendanceCalendar::class)->today();

        return [
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'due_on'        => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today,
                'before_or_equal:'.CarbonImmutable::parse($today)->addDays(self::MAX_DAYS)->toDateString()],
            'reason'        => ['required', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'due_on.after_or_equal'  => 'لا تُمدَّد المهلة إلى يوم مضى.',
            'due_on.before_or_equal' => 'لا تُمدَّد المهلة أكثر من '.self::MAX_DAYS.' يوماً من اليوم.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['department_id' => 'الإدارة', 'due_on' => 'المهلة الجديدة', 'reason' => 'السبب'];
    }
}
