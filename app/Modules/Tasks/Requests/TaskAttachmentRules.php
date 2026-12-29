<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Requests;

/**
 * The files a task, a submission or a comment carries: the announcements'
 * types and size, ten at a time — work handed in may be a sheet or a slide
 * deck, not only a scan.
 */
final class TaskAttachmentRules
{
    public const MAX_KB = 20480;

    public const MAX_FILES = 10;

    public const MESSAGE = 'المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.';

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'attachments'   => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_FILES],
            'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,gif,doc,docx,xls,xlsx,ppt,pptx,txt', 'max:'.self::MAX_KB],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'attachments.array'      => self::MESSAGE,
            'attachments.max'        => 'لا تزيد المرفقات على 10.',
            'attachments.*.file'     => self::MESSAGE,
            'attachments.*.mimes'    => self::MESSAGE,
            'attachments.*.max'      => self::MESSAGE,
            'attachments.*.uploaded' => self::MESSAGE,
        ];
    }
}
