<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Resources;

use App\Modules\Scheduling\Models\OfficialHoliday;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OfficialHoliday
 */
class OfficialHolidayResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'starts_on'  => $this->starts_on->toDateString(),
            'ends_on'    => $this->ends_on->toDateString(),
            'days'       => $this->days(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
