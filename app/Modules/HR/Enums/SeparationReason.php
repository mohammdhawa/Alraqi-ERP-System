<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/**
 * Why someone's service ends (end-of-service design §4.1; the round's H13).
 * A death and a transfer to a sister company need no approval (H14).
 */
enum SeparationReason: int
{
    case Resignation = 1;
    case Dismissal   = 2;
    case ContractEnd = 3;
    case Transfer    = 4;
    case Retirement  = 5;
    case Death       = 6;
    case Other       = 7;

    public function label(): string
    {
        return match ($this) {
            self::Resignation => 'استقالة',
            self::Dismissal   => 'إنهاء من الشركة',
            self::ContractEnd => 'انتهاء عقد',
            self::Transfer    => 'نقل إلى شركة شقيقة',
            self::Retirement  => 'تقاعد',
            self::Death       => 'وفاة',
            self::Other       => 'أخرى',
        };
    }

    public function needsApproval(): bool
    {
        return ! in_array($this, [self::Transfer, self::Death], true);
    }

    /** @return 'company'|'explanation'|null the field this reason cannot do without */
    public function asks(): ?string
    {
        return match ($this) {
            self::Transfer => 'company',
            self::Other    => 'explanation',
            default        => null,
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }

    /** @return array{value: int, label: string, asks: ?string, needs_approval: bool} for the form that records it */
    public function describe(): array
    {
        return [...$this->toArray(), 'asks' => $this->asks(), 'needs_approval' => $this->needsApproval()];
    }

    /** @return list<array{value: int, label: string, asks: ?string, needs_approval: bool}> */
    public static function describeAll(): array
    {
        return array_map(static fn (self $reason): array => $reason->describe(), self::cases());
    }
}
