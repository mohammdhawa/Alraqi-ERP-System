<?php

declare(strict_types=1);

namespace App\Modules\Requests\Enums;

/** Whether a type of request takes files (administrative requests design §8). */
enum AttachmentRule: int
{
    case None     = 1;
    case Optional = 2;
    case Required = 3;

    public function label(): string
    {
        return match ($this) {
            self::None     => 'بلا مرفقات',
            self::Optional => 'اختياري',
            self::Required => 'مطلوب',
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
