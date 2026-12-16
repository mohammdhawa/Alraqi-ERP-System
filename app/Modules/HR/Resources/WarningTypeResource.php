<?php

declare(strict_types=1);

namespace App\Modules\HR\Resources;

use App\Modules\HR\Models\WarningType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WarningType */
class WarningTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'criterion'       => $this->criterion->value,
            'criterion_label' => $this->criterion->label(),
            'is_active'       => $this->is_active,
        ];
    }
}
