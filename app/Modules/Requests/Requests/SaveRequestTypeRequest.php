<?php

declare(strict_types=1);

namespace App\Modules\Requests\Requests;

use App\Modules\Departments\Models\Department;
use App\Modules\Requests\Enums\AttachmentRule;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Requests\Support\RequestRoute;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adding or editing a type (administrative requests design §8). The name and
 * the approvers of a built-in one are the owner's.
 */
class SaveRequestTypeRequest extends FormRequest
{
    private const MOST_STEPS = 3;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $type = $this->type();
        $required = $type === null ? 'required' : 'sometimes';

        return [
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active'   => ['sometimes', 'boolean'],
            ...($type?->isBuiltIn() === true ? array_fill_keys(['name', 'route', 'attachment'], ['prohibited']) : [
                'name' => [$required, 'string', 'max:100',
                    Rule::unique('administrative_request_types', 'name')->whereNull('deleted_at')->ignore($type?->id)],
                'route'      => [$required, 'array', 'list', 'min:1', 'max:'.self::MOST_STEPS, $this->approvers(...)],
                'attachment' => [$required, 'integer', Rule::enum(AttachmentRule::class)],
            ]),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.unique' => 'يوجد نوع طلب بهذا الاسم.',
            'route.max'   => 'ثلاثة معتمدين على الأكثر.',
            ...array_fill_keys(['name.prohibited', 'route.prohibited', 'attachment.prohibited'], 'لا يتغيّر في الأنواع الأساسية إلا الشرح والتفعيل.'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => 'اسم النوع', 'description' => 'الشرح', 'route' => 'المعتمدون', 'attachment' => 'المرفقات', 'is_active' => 'حالة النوع'];
    }

    /** @return array<string, mixed> as it is kept */
    public function values(): array
    {
        $values = $this->validated();

        return isset($values['route']) ? [...$values, 'route' => array_map(self::entry(...), $values['route'])] : $values;
    }

    private function type(): ?AdministrativeRequestType
    {
        $type = $this->route('administrativeRequestType');

        return $type instanceof AdministrativeRequestType ? $type : null;
    }

    private function approvers(string $attribute, mixed $value, Closure $fail): void
    {
        $entries = array_map(self::entry(...), (array) $value);
        $units = array_column(array_filter($entries, is_array(...)), 'unit');

        if (in_array(null, $entries, true)) {
            $fail('المعتمد غير معروف.');
        } elseif (count(array_unique($entries, SORT_REGULAR)) !== count($entries)) {
            $fail('المعتمد نفسه مذكور مرتين.');
        } elseif (Department::query()->whereKey($units)->count() !== count($units)) {
            $fail('الوحدة المحددة غير موجودة.');
        }
    }

    /** @return string|array{unit: int}|null null for what is none of the three */
    private static function entry(mixed $entry): string|array|null
    {
        return match (true) {
            $entry === RequestRoute::MANAGER, $entry === RequestRoute::HR => $entry,
            is_array($entry) && array_keys($entry) === ['unit'] && filter_var($entry['unit'], FILTER_VALIDATE_INT) !== false => ['unit' => (int) $entry['unit']],
            default => null,
        };
    }
}
