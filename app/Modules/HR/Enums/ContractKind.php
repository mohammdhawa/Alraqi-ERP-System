<?php

declare(strict_types=1);

namespace App\Modules\HR\Enums;

/**
 * نوع العقد — the kinds HR's own sheet names, and the open contract of a
 * tenured employee (contracts design §4). HR picks it; it is never worked out
 * from the length. The clients take the list and its rules from `describe()`,
 * so a kind HR adds (H9) reaches them without a release.
 */
enum ContractKind: int
{
    case Short    = 1;   // قصير
    case Long     = 2;   // طويل
    case Transfer = 3;   // نقل
    case Open     = 4;   // مفتوح

    public function label(): string
    {
        return match ($this) {
            self::Short    => 'قصير',
            self::Long     => 'طويل',
            self::Transfer => 'نقل',
            self::Open     => 'مفتوح',
        };
    }

    /** @return 'required'|'optional'|'none' what it asks of the last day */
    public function endsOn(): string
    {
        return match ($this) {
            self::Short, self::Long => 'required',
            self::Transfer          => 'optional',
            self::Open              => 'none',
        };
    }

    /** How many months after its first day a form proposes the last. */
    public function proposedMonths(): ?int
    {
        return match ($this) {
            self::Short                => 3,
            self::Long                 => 12,
            self::Transfer, self::Open => null,
        };
    }

    /** @return array{value: int, label: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label()];
    }

    /** @return array{value: int, label: string, ends_on: string, proposed_months: ?int} */
    public function describe(): array
    {
        return [...$this->toArray(), 'ends_on' => $this->endsOn(), 'proposed_months' => $this->proposedMonths()];
    }

    /** @return list<array{value: int, label: string, ends_on: string, proposed_months: ?int}> */
    public static function describeAll(): array
    {
        return array_map(static fn (self $kind): array => $kind->describe(), self::cases());
    }
}
