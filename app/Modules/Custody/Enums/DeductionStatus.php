<?php

declare(strict_types=1);

namespace App\Modules\Custody\Enums;

/** Where a proposed deduction stands (custody design §7). */
enum DeductionStatus: int
{
    case Waiting   = 1;   // with المدير العام; the employee knows nothing of it
    case Approved  = 2;
    case Rejected  = 3;
    case Cancelled = 4;
    case Taken     = 5;

    public function label(): string
    {
        return match ($this) {
            self::Waiting   => 'بانتظار المدير العام',
            self::Approved  => 'معتمد',
            self::Rejected  => 'مرفوض',
            self::Cancelled => 'ملغى',
            self::Taken     => 'نُفّذ',
        };
    }

    /** What happened has one of these at most. */
    public function isLive(): bool
    {
        return in_array($this, self::live(), true);
    }

    /** @return list<self> */
    public static function live(): array
    {
        return [self::Waiting, self::Approved, self::Taken];
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
