<?php

declare(strict_types=1);

namespace App\Modules\Custody\Enums;

/** Where one handover stands (custody design §5.3). */
enum HandoverStatus: int
{
    case Awaiting  = 1;
    case Objected  = 2;
    case Signed    = 3;
    case Returned  = 4;
    case Lost      = 5;
    case Cancelled = 6;   // entered by mistake, before it was signed

    public function label(): string
    {
        return match ($this) {
            self::Awaiting  => 'بانتظار التوقيع',
            self::Objected  => 'معترض عليها',
            self::Signed    => 'موقّعة',
            self::Returned  => 'أُعيدت',
            self::Lost      => 'فُقدت',
            self::Cancelled => 'ملغاة',
        };
    }

    /** The item is in their hands: it has one of these at most. */
    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    public function isUnsigned(): bool
    {
        return in_array($this, self::unsigned(), true);
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Awaiting, self::Objected, self::Signed];
    }

    /** @return list<self> */
    public static function unsigned(): array
    {
        return [self::Awaiting, self::Objected];
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
