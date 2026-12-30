<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/** Where the ending of a service stands (end-of-service design §4.2). */
enum SeparationStatus: int
{
    case Pending   = 1;   // with المدير العام; nothing has changed for the employee
    case Approved  = 2;   // the last day is not over
    case Closed    = 3;
    case Rejected  = 4;
    case Cancelled = 5;

    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'بانتظار الاعتماد',
            self::Approved  => 'معتمد',
            self::Closed    => 'مغلق',
            self::Rejected  => 'مرفوض',
            self::Cancelled => 'ملغى',
        };
    }

    /** Still to come: a person has one of these at most. */
    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Pending, self::Approved];
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
