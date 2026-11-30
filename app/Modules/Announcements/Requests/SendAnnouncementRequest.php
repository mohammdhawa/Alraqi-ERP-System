<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Requests;

use App\Modules\Announcements\Enums\AnnouncementAudience;
use App\Modules\Announcements\Exceptions\NotAnAnnouncementSenderException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * An announcement to send (D26.3): a title, a plain text, an audience and up
 * to ten common files. Who may send is checked first, in authorize().
 */
class SendAnnouncementRequest extends FormRequest
{
    public const MAX_ATTACHMENTS = 10;

    public const MAX_KB = 20480;

    private const ATTACHMENT_MESSAGE = 'المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.';

    private const AUDIENCE_MESSAGE = 'الفئة المستهدفة غير صالحة.';

    private const UNIT_MESSAGE = 'الوحدة المحددة غير موجودة.';

    /**
     * The sender gate in its own words (D26.1), before any field is read, so
     * a non-sender never sees field errors.
     *
     * @throws NotAnAnnouncementSenderException
     */
    public function authorize(): bool
    {
        if (Gate::denies('announcements.send')) {
            throw new NotAnAnnouncementSenderException;
        }

        return true;
    }

    public function rules(): array
    {
        $unit = (string) AnnouncementAudience::Unit->value;

        return [
            'title'         => ['required', 'string', 'max:150'],
            'body'          => ['required', 'string', 'max:5000'],
            'audience'      => ['required', 'integer', Rule::enum(AnnouncementAudience::class)],
            'unit_id'       => [
                "required_if:audience,{$unit}",
                "prohibited_unless:audience,{$unit}",
                'integer',
                Rule::exists('departments', 'id')->whereNull('deleted_at'),
            ],
            'attachments'   => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_ATTACHMENTS],
            'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,gif,doc,docx,xls,xlsx,ppt,pptx,txt', 'max:'.self::MAX_KB],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required'            => 'عنوان الإعلان مطلوب.',
            'title.string'              => 'عنوان الإعلان مطلوب.',
            'title.max'                 => 'عنوان الإعلان لا يزيد على 150 حرفاً.',
            'body.required'             => 'نص الإعلان مطلوب.',
            'body.string'               => 'نص الإعلان مطلوب.',
            'body.max'                  => 'نص الإعلان لا يزيد على 5000 حرف.',
            'audience.required'         => 'الفئة المستهدفة مطلوبة.',
            'audience.integer'          => self::AUDIENCE_MESSAGE,
            'audience.enum'             => self::AUDIENCE_MESSAGE,
            'unit_id.required_if'       => 'حدد الوحدة المستهدفة.',
            'unit_id.prohibited_unless' => 'لا تُحدد وحدة إلا لإعلان موجّه إلى وحدة.',
            'unit_id.integer'           => self::UNIT_MESSAGE,
            'unit_id.exists'            => self::UNIT_MESSAGE,
            'attachments.array'         => self::ATTACHMENT_MESSAGE,
            'attachments.max'           => 'لا تزيد المرفقات على 10.',
            'attachments.*.file'        => self::ATTACHMENT_MESSAGE,
            'attachments.*.mimes'       => self::ATTACHMENT_MESSAGE,
            'attachments.*.max'         => self::ATTACHMENT_MESSAGE,
            'attachments.*.uploaded'    => self::ATTACHMENT_MESSAGE,
        ];
    }

    /**
     * @return array{title: string, body: string, audience: AnnouncementAudience, unit_id: int|null, attachments: array<int, UploadedFile>}
     */
    public function toInput(): array
    {
        $audience = AnnouncementAudience::from((int) $this->validated('audience'));

        return [
            'title'       => (string) $this->validated('title'),
            'body'        => (string) $this->validated('body'),
            'audience'    => $audience,
            'unit_id'     => $audience === AnnouncementAudience::Unit ? (int) $this->validated('unit_id') : null,
            'attachments' => array_values(array_filter((array) $this->file('attachments'), static fn ($file): bool => $file instanceof UploadedFile)),
        ];
    }
}
