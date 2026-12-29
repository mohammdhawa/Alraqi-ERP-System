<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Support\Quarter;
use Illuminate\Validation\Validator;

/** A request naming a quarter as {year, quarter}. */
trait NamesAQuarter
{
    public function quarter(): Quarter
    {
        return new Quarter($this->integer('year'), $this->integer('quarter'));
    }

    /** @return array<string, array<int, mixed>> */
    protected function quarterRules(): array
    {
        return [
            'year'    => ['required', 'integer', 'between:2026,2100'],
            'quarter' => ['required', 'integer', 'between:1,4'],
        ];
    }

    protected function quarterIsValid(Validator $validator): bool
    {
        return ! $validator->errors()->hasAny(['year', 'quarter']);
    }
}
