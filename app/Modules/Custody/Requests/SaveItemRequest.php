<?php

declare(strict_types=1);

namespace App\Modules\Custody\Requests;

use App\Modules\Custody\Enums\ItemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A card: adding one, and correcting only what is sent (custody design §4). */
class SaveItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return self::card($this->isMethod('post') ? 'required' : 'sometimes');
    }

    /** @return array<string, array<int, mixed>> */
    public static function card(string $presence, string $prefix = ''): array
    {
        return [
            "{$prefix}type"   => [$presence, ...($presence === 'sometimes' ? ['required'] : []), Rule::enum(ItemType::class)],
            "{$prefix}name"   => [$presence, ...($presence === 'sometimes' ? ['required'] : []), 'string', 'max:150'],
            "{$prefix}number" => ['sometimes', 'nullable', 'string', 'max:100'],
            "{$prefix}value"  => ['sometimes', 'nullable', ...self::money()],
            "{$prefix}note"   => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return list<string> dollars: more than nothing, and no finer than a cent */
    public static function money(): array
    {
        return ['numeric', 'gt:0', 'decimal:0,2', 'max:9999999999.99'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::cardAttributes();
    }

    /** @return array<string, string> */
    public static function cardAttributes(string $prefix = ''): array
    {
        return [
            "{$prefix}type"   => 'النوع',
            "{$prefix}name"   => 'الاسم',
            "{$prefix}number" => 'الرقم',
            "{$prefix}value"  => 'القيمة',
            "{$prefix}note"   => 'الملاحظة',
        ];
    }
}
