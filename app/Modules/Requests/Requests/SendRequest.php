<?php

declare(strict_types=1);

namespace App\Modules\Requests\Requests;

use App\Modules\Leave\Requests\AttachmentRules;
use App\Modules\Me\Services\SelfEmployee;
use App\Modules\Requests\Enums\AttachmentRule;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Requests\Services\RequestSending;
use App\Modules\Requests\Services\RequestTypes;
use App\Modules\Requests\Support\DataChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** POST /api/me/requests: what is asked depends on the type (administrative requests design §4, §8). */
class SendRequest extends FormRequest
{
    private AdministrativeRequestType $type;

    public function authorize(): bool
    {
        return true;
    }

    /** The type first: with none, there is nothing to check the rest against. */
    protected function prepareForValidation(): void
    {
        $employee = app(SelfEmployee::class)->of($this->user());   // 403 for an account with no employee
        $id = $this->input('type_id');

        $this->type = (is_numeric($id) ? app(RequestTypes::class)->offered((int) $id, $employee) : null)
            ?? throw ValidationException::withMessages(['type_id' => RequestTypes::NOT_OFFERED]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $asksForData = $this->type->key?->form() === 'data_change';

        return [
            'text'    => [$asksForData ? 'nullable' : 'required', 'string', 'max:2000'],
            'changes' => $asksForData ? ['required', 'array:'.implode(',', array_keys(DataChange::FIELDS))] : ['prohibited'],
            ...($asksForData ? Arr::prependKeysWith(DataChange::rules(), 'changes.') : []),
            ...match ($this->type->attachment) {
                AttachmentRule::None     => ['attachments' => ['prohibited']],
                AttachmentRule::Optional => AttachmentRules::rules(),
                AttachmentRule::Required => ['attachments' => ['required', 'array', 'max:'.config('leave.attachments.max_files')]] + AttachmentRules::rules(),
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'text.required'          => 'اكتب طلبك.',
            'text.max'               => 'النص طويل: 2000 حرف على الأكثر.',
            'changes.required'       => RequestSending::NOTHING_CHANGED,
            'changes.array'          => 'لا يمكن طلب تغيير هذه البيانات من هنا.',
            'changes.prohibited'     => 'هذا الطلب لا يغيّر البيانات.',
            'attachments.prohibited' => 'هذا الطلب لا يقبل مرفقات.',
            'attachments.required'   => 'يجب إرفاق ملف.',
        ] + AttachmentRules::messages();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return Arr::prependKeysWith(DataChange::FIELDS, 'changes.');
    }

    public function type(): AdministrativeRequestType
    {
        return $this->type;
    }

    public function text(): ?string
    {
        $text = trim((string) $this->validated('text'));

        return $text === '' ? null : $text;
    }

    /** @return array<string, mixed> */
    public function changes(): array
    {
        return (array) $this->validated('changes', []);
    }

    /** @return list<UploadedFile> */
    public function uploads(): array
    {
        return array_values(array_filter((array) $this->file('attachments', [])));
    }
}
