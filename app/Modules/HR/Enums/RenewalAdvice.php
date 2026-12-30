<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/** The direct manager's opinion on a renewal (contracts design §7). HR decides. */
enum RenewalAdvice: int
{
    case Renew      = 1;
    case DoNotRenew = 2;

    public function label(): string
    {
        return match ($this) {
            self::Renew      => 'أنصح بالتجديد',
            self::DoNotRenew => 'لا أنصح بالتجديد',
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }
}
