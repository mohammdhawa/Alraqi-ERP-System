<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Enums\EmployeeDocumentType;
use Illuminate\Validation\Rule;

/**
 * What a paper's details and its file must be, whoever sends it (employee file
 * design §4): one definition for the record, the app and the review.
 */
final class PaperRules
{
    public const MAX_KB = 10240;

    /**
     * @param  list<EmployeeDocumentType>  $types
     * @return array<string, array<int, mixed>>
     */
    public static function details(array $types, mixed $type): array
    {
        $chosen = is_numeric($type) ? EmployeeDocumentType::tryFrom((int) $type) : null;

        return [
            'type'       => ['required', 'integer', Rule::in(array_map(static fn (EmployeeDocumentType $one): int => $one->value, $types))],
            'title'      => [$chosen?->needsTitle() ? 'required' : 'nullable', 'string', 'max:255'],
            'issuer'     => ['nullable', 'string', 'max:255'],
            'issued_at'  => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.app(AttendanceCalendar::class)->today()],
            'expires_at' => $chosen?->hasExpiry() === false
                ? ['prohibited']
                : ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_at'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public static function file(): array
    {
        return ['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.self::MAX_KB]];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'type.required'             => 'نوع الورقة مطلوب.',
            'type.in'                   => 'لا تُضاف ورقة من هذا النوع هنا.',
            'title.required'            => 'اكتب عنواناً يبيّن ما هي الورقة.',
            'issued_at.date_format'     => 'تاريخ الإصدار غير صالح.',
            'issued_at.before_or_equal' => 'تاريخ الإصدار لا يمكن أن يكون في المستقبل.',
            'expires_at.date_format'    => 'تاريخ الانتهاء غير صالح.',
            'expires_at.after_or_equal' => 'تاريخ الانتهاء لا يمكن أن يسبق تاريخ الإصدار.',
            'expires_at.prohibited'     => 'تاريخ نهاية العقد يُسجَّل في العقود، لا على الورقة.',
            'file.required'             => 'الملف مطلوب.',
            'file.file'                 => 'المرفق يجب أن يكون ملفاً.',
            'file.uploaded'             => 'تعذّر رفع الملف. حجمه يجب ألا يتجاوز 10 ميغابايت.',
            'file.mimes'                => 'الملف يجب أن يكون PDF أو صورة (JPG أو PNG).',
            'file.max'                  => 'حجم الملف يجب ألا يتجاوز 10 ميغابايت.',
        ];
    }
}
