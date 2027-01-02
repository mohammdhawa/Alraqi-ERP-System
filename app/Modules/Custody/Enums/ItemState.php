<?php

declare(strict_types=1);

namespace App\Modules\Custody\Enums;

/** Where an item is (custody design §4). It follows from its handovers; only خارج الاستعمال is chosen. */
enum ItemState: int
{
    case WithEmployee = 1;
    case Available    = 2;
    case Lost         = 3;
    case Retired      = 4;

    public function label(): string
    {
        return match ($this) {
            self::WithEmployee => 'مع موظف',
            self::Available    => 'متاح',
            self::Lost         => 'مفقود',
            self::Retired      => 'خارج الاستعمال',
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
