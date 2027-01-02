<?php

declare(strict_types=1);

namespace App\Modules\Custody\Enums;

/** What is handed to people (custody design §4). */
enum ItemType: int
{
    case Computer = 1;
    case Phone    = 2;
    case Line     = 3;
    case Car      = 4;
    case Keys     = 5;
    case Tools    = 6;
    case Other    = 7;   // its name says what it is

    public function label(): string
    {
        return match ($this) {
            self::Computer => 'حاسوب',
            self::Phone    => 'هاتف',
            self::Line     => 'خط',
            self::Car      => 'سيارة',
            self::Keys     => 'مفاتيح',
            self::Tools    => 'عدّة',
            self::Other    => 'أخرى',
        };
    }

    /** What its number is called. */
    public function numberLabel(): string
    {
        return match ($this) {
            self::Line => 'رقم الخط',
            self::Car  => 'رقم اللوحة',
            default    => 'الرقم التسلسلي',
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
