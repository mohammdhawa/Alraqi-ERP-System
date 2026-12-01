<?php

declare(strict_types=1);

namespace App\Modules\Documents\Requests;

use App\Modules\Documents\Enums\DocumentKind;
use App\Modules\Documents\Enums\DocumentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/documents (documents design §7.7). Who may read the `all` box is
 * the controller's, so its refusal carries its own words.
 */
class DocumentsIndexRequest extends FormRequest
{
    public const BOXES = ['incoming', 'outgoing', 'mine', 'all'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'box'    => ['required', 'string', Rule::in(self::BOXES)],
            'status' => ['sometimes', 'nullable', 'integer', Rule::enum(DocumentStatus::class)],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
            // The «جميع المستندات» filters (documents design §7.7), accepted on
            // every box. An unknown id narrows to nobody; it is not refused.
            'kind'         => ['sometimes', 'nullable', 'integer', Rule::enum(DocumentKind::class)],
            'unit_id'      => ['sometimes', 'nullable', 'integer', 'min:1'],
            'creator_id'   => ['sometimes', 'nullable', 'integer', 'min:1'],
            'template_id'  => ['sometimes', 'nullable', 'integer', 'min:1'],
            'created_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'created_to'   => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:created_from'],
        ];
    }

    public function messages(): array
    {
        return [
            'box.required'   => 'صندوق المستندات مطلوب.',
            'box.in'         => 'صندوق المستندات غير صالح.',
            'box.string'     => 'صندوق المستندات غير صالح.',
            'status.integer' => 'حالة المستند غير صالحة.',
            'status.enum'    => 'حالة المستند غير صالحة.',
            'search.string'  => 'نص البحث غير صالح.',
            'search.max'     => 'نص البحث لا يزيد على 200 حرف.',

            'kind.integer'                => 'نوع المستند غير صالح.',
            'kind.enum'                   => 'نوع المستند غير صالح.',
            'unit_id.integer'             => 'الوحدة المختارة غير صالحة.',
            'unit_id.min'                 => 'الوحدة المختارة غير صالحة.',
            'creator_id.integer'          => 'المنشئ المختار غير صالح.',
            'creator_id.min'              => 'المنشئ المختار غير صالح.',
            'template_id.integer'         => 'القالب المختار غير صالح.',
            'template_id.min'             => 'القالب المختار غير صالح.',
            'created_from.date_format'    => 'تاريخ البداية غير صالح.',
            'created_to.date_format'      => 'تاريخ النهاية غير صالح.',
            'created_to.after_or_equal'   => 'تاريخ النهاية يجب أن يكون بعد تاريخ البداية أو مساوياً له.',
        ];
    }

    /**
     * The «جميع المستندات» filters that were given, validated.
     *
     * @return array{kind?: DocumentKind, unit_id?: int, creator_id?: int, template_id?: int, created_from?: string, created_to?: string}
     */
    public function filters(): array
    {
        $filters = [];

        if (($kind = $this->validated('kind')) !== null) {
            $filters['kind'] = DocumentKind::from((int) $kind);
        }

        foreach (['unit_id', 'creator_id', 'template_id'] as $key) {
            if (($id = $this->validated($key)) !== null) {
                $filters[$key] = (int) $id;
            }
        }

        foreach (['created_from', 'created_to'] as $key) {
            if (($day = $this->validated($key)) !== null) {
                $filters[$key] = (string) $day;
            }
        }

        return $filters;
    }

    public function box(): string
    {
        return (string) $this->validated('box');
    }

    public function status(): ?DocumentStatus
    {
        $status = $this->validated('status');

        return $status === null ? null : DocumentStatus::from((int) $status);
    }

    public function search(): ?string
    {
        $search = trim((string) $this->validated('search'));

        return $search === '' ? null : $search;
    }
}
