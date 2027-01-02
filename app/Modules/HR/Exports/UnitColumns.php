<?php

declare(strict_types=1);

namespace App\Modules\HR\Exports;

use App\Modules\Departments\Support\UnitPath;
use App\Shared\Export\ExportColumn;
use Closure;

/** الإدارة، القسم، المكتب — a person's unit in three columns, as HR's workbook has it, in every exported file. */
final class UnitColumns
{
    /**
     * @param  Closure(mixed): mixed  $unitId  of a row
     * @return list<ExportColumn>
     */
    public static function of(UnitPath $units, Closure $unitId): array
    {
        $at = static fn (string $level): Closure => static function (mixed $row) use ($units, $unitId, $level): ?string {
            $id = $unitId($row);

            return $units->of($id === null ? null : (int) $id)[$level];
        };

        return [
            ExportColumn::text('الإدارة', $at('division'), 22),
            ExportColumn::text('القسم', $at('section'), 20),
            ExportColumn::text('المكتب', $at('office'), 20),
        ];
    }
}
