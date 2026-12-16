<?php

declare(strict_types=1);

namespace App\Modules\Performance\Resources;

use App\Modules\HR\Models\JobTitle;
use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Performance\Support\VersionStanding;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PerformanceTemplate */
class TemplateResource extends JsonResource
{
    /** Weights are keyed by criterion number; Laravel renumbers such keys otherwise. */
    public bool $preserveKeys = true;

    public function __construct(PerformanceTemplate $template, private readonly VersionStanding $standing)
    {
        parent::__construct($template);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'is_default' => $this->is_default,
            'job_titles' => $this->jobTitles->map(static fn (JobTitle $title): array => ['id' => $title->id, 'name' => $title->name])->values()->all(),
            // Newest quarter first; weights by criterion number.
            'versions' => $this->versions->map(fn (PerformanceTemplateVersion $version): array => [
                'id' => $version->id,
                ...$this->standing->of($version, $this->versions),
                'weights' => $version->weights(),
            ])->values()->all(),
        ];
    }
}
