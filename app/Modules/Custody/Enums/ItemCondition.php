<?php

declare(strict_types=1);

namespace App\Modules\Custody\Enums;

/** The condition an item went out in, or came back in (custody design §5.1, §6). */
enum ItemCondition: int
{
    case New     = 1;
    case Good    = 2;
    case Flawed  = 3;
    case Damaged = 4;

    public function label(): string
    {
        return match ($this) {
            self::New     => 'جديد',
            self::Good    => 'جيد',
            self::Flawed  => 'فيه عيوب',
            self::Damaged => 'تالف',
        };
    }

    /** Whether what is wrong with it has to be said. */
    public function needsWords(): bool
    {
        return $this === self::Flawed || $this === self::Damaged;
    }

    /** @return list<self> */
    public static function handingOver(): array
    {
        return [self::New, self::Good, self::Flawed];
    }

    /** @return list<self> */
    public static function returning(): array
    {
        return [self::Good, self::Flawed, self::Damaged];
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
