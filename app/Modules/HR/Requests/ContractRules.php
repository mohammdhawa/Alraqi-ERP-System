<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\ContractKind;
use Illuminate\Validation\Rule;

/** What a contract and its signed copy must be (contracts design §4). */
final class ContractRules
{
    /** @return array<string, array<int, mixed>> */
    public static function details(mixed $kind): array
    {
        $chosen = is_numeric($kind) ? ContractKind::tryFrom((int) $kind) : null;

        return [
            'kind'               => ['required', Rule::enum(ContractKind::class)],
            'starts_on'          => ['required', 'date_format:Y-m-d'],
            'ends_on'            => $chosen?->endsOn() === 'none'
                ? ['prohibited']
                : [$chosen?->endsOn() === 'required' ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'note'               => ['nullable', 'string', 'max:1000'],
            'confirm_shortening' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, array<int, mixed>> a scan, or a paper already on the record */
    public static function copy(): array
    {
        return [
            'file'                 => ['nullable', ...array_values(array_diff(PaperRules::file()['file'], ['required']))],
            'employee_document_id' => ['nullable', 'integer', 'prohibits:file'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            ...PaperRules::messages(),
            'kind.required'                    => 'نوع العقد مطلوب.',
            'kind.enum'                        => 'نوع العقد غير معروف.',
            'starts_on.required'               => 'أول يوم في العقد مطلوب.',
            'starts_on.date_format'            => 'أول يوم في العقد غير صالح.',
            'ends_on.required'                 => 'آخر يوم في العقد مطلوب لهذا النوع.',
            'ends_on.prohibited'               => 'العقد المفتوح بلا تاريخ نهاية.',
            'ends_on.date_format'              => 'آخر يوم في العقد غير صالح.',
            'ends_on.after_or_equal'           => 'آخر يوم في العقد لا يمكن أن يسبق أوله.',
            'note.max'                         => 'الملاحظة طويلة.',
            'file.required_without'            => 'اختر ملفاً أو ورقة من ملف الموظف.',
            'employee_document_id.prohibits'   => 'اختر ملفاً أو ورقة من ملف الموظف، لا الاثنين.',
        ];
    }
}
