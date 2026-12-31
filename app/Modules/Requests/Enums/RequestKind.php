<?php

declare(strict_types=1);

namespace App\Modules\Requests\Enums;

/**
 * The types that do their own work when approved, or that the owner's answer
 * H20 fixed (administrative requests design §4). A type HR adds has none.
 */
enum RequestKind: string
{
    case DataChange = 'data_change';   // تعديل بيانات
    case General    = 'general';       // طلب عام

    /** The form it is asked on; a type HR adds is asked on `text`. */
    public function form(): string
    {
        return $this === self::DataChange ? 'data_change' : 'text';
    }

    /** Whether a second one waits for the first to be decided. */
    public function oneAtATime(): bool
    {
        return $this === self::DataChange;
    }
}
