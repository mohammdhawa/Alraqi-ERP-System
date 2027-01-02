<?php

declare(strict_types=1);

namespace App\Modules\Custody\Enums;

/** The tabs of the custody page, as a client names them (custody design §12). */
enum CustodyTab: string
{
    case WithEmployees = 'with_employees';
    case Unsigned      = 'unsigned';      // what was objected to as well
    case Left          = 'left';
    case Available     = 'available';
    case Lost          = 'lost';
    case Deductions    = 'deductions';    // what happened and is not settled yet, or not taken
    case Retired       = 'retired';

    public function label(): string
    {
        return match ($this) {
            self::WithEmployees => 'مع الموظفين',
            self::Unsigned      => 'لم يوقّع',
            self::Left          => 'مع من ترك العمل',
            self::Available     => 'متاح',
            self::Lost          => 'مفقود',
            self::Deductions    => 'حسومات',
            self::Retired       => 'خارج الاستعمال',
        };
    }

    public function itemState(): ItemState
    {
        return match ($this) {
            self::Available => ItemState::Available,
            self::Lost      => ItemState::Lost,
            self::Retired   => ItemState::Retired,
            default         => ItemState::WithEmployee,
        };
    }

    /** With nobody, so in no unit: for whoever reads the whole company. */
    public function isNobodys(): bool
    {
        return $this === self::Available || $this === self::Retired;
    }
}
