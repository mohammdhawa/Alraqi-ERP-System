<?php

declare(strict_types=1);

namespace App\Modules\Performance\Resources;

use App\Modules\Departments\Models\Department;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceCycleExtension;
use App\Modules\Performance\Services\CycleProgress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PerformanceCycle */
class CycleResource extends JsonResource
{
    /** Counts are keyed by status; Laravel renumbers such keys otherwise. */
    public bool $preserveKeys = true;

    private bool $detailed = false;

    /** With its progress and extensions: one cycle's screen, not the list's. */
    public function detailed(): self
    {
        $this->detailed = true;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'year'             => $this->year,
            'quarter'          => $this->quarter,
            'label'            => $this->period()->label(),
            'starts_on'        => $this->starts_on->toDateString(),
            'ends_on'          => $this->ends_on->toDateString(),
            'status'           => $this->status->value,
            'status_label'     => $this->status->label(),
            // None = the whole company.
            'units'            => $this->units->map(static fn (Department $unit): array => ['id' => $unit->id, 'name' => $unit->name])->values()->all(),
            'entry_started_at' => $this->entry_started_at?->toIso8601String(),
            'entry_due_on'     => $this->entry_due_on?->toDateString(),
            'progress'         => $this->when($this->detailed, fn (): ?array => app(CycleProgress::class)->for($this->resource)),
            'extensions'       => $this->when($this->detailed, fn (): array => $this->extensions->load('division')->map(static fn (PerformanceCycleExtension $extension): array => [
                'id'         => $extension->id,
                'division'   => $extension->division === null ? null : ['id' => $extension->division->id, 'name' => $extension->division->name],
                'due_on'     => $extension->due_on->toDateString(),
                'reason'     => $extension->reason,
                'created_at' => $extension->created_at?->toIso8601String(),
            ])->all()),
        ];
    }
}
