<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Requests;

use App\Modules\Scheduling\Models\OfficialHoliday;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Adding or editing an official holiday (tasks design §10). Past dates are
 * allowed: HR may record a holiday late. A holiday ends on or after its start,
 * lasts at most 31 days, and overlaps no other live holiday. On PATCH the
 * checks read the holiday's stored end for a field not sent.
 */
class OfficialHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name'      => [$required, 'string', 'max:100'],
            'starts_on' => [$required, 'date_format:Y-m-d'],
            'ends_on'   => [$required, 'date_format:Y-m-d'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['starts_on', 'ends_on'])) {
                return;
            }

            $holiday = $this->holiday();
            $from = (string) ($this->input('starts_on') ?? $holiday?->starts_on->toDateString());
            $to = (string) ($this->input('ends_on') ?? $holiday?->ends_on->toDateString());

            if ($to < $from) {
                $validator->errors()->add('ends_on', 'لا يمكن أن تنتهي العطلة قبل أن تبدأ.');

                return;
            }
            if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1 > OfficialHoliday::MAX_DAYS) {
                $validator->errors()->add('ends_on', 'لا تتجاوز العطلة الواحدة 31 يوماً.');

                return;
            }

            $other = OfficialHoliday::query()->overlapping($from, $to)
                ->when($holiday !== null, fn ($q) => $q->whereKeyNot($holiday->getKey()))
                ->orderBy('starts_on')->first();
            if ($other !== null) {
                $validator->errors()->add('starts_on', "تتداخل هذه العطلة مع عطلة «{$other->name}».");
            }
        }];
    }

    private function holiday(): ?OfficialHoliday
    {
        $holiday = $this->route('holiday');

        return $holiday instanceof OfficialHoliday ? $holiday : null;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name'      => 'اسم العطلة',
            'starts_on' => 'تاريخ البدء',
            'ends_on'   => 'تاريخ الانتهاء',
        ];
    }
}
