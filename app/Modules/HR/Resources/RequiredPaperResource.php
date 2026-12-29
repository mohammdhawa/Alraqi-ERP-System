<?php

declare(strict_types=1);

namespace App\Modules\HR\Resources;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperState;

/** Where one employee stands with each paper required of them, for HR and for them. */
final class RequiredPaperResource
{
    /**
     * @param  array<int, array{type: EmployeeDocumentType, state: PaperState}>  $states
     * @return list<array{type: array{value: int, label: string}, state: array{value: string, label: string}}>
     */
    public static function list(array $states): array
    {
        return array_values(array_map(static fn (array $line): array => [
            'type'  => $line['type']->toArray(),
            'state' => $line['state']->toArray(),
        ], $states));
    }
}
