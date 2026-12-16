<?php

declare(strict_types=1);

namespace App\Modules\Performance\Resources;

use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Support\VersionStanding;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** @mixin PerformanceRuleVersion */
class RuleVersionResource extends JsonResource
{
    /** Thresholds are keyed by score; Laravel renumbers such keys otherwise. */
    public bool $preserveKeys = true;

    /** @param  Collection<int, PerformanceRuleVersion>  $versions  all of them, newest first */
    public function __construct(
        private readonly PerformanceRuleVersion $version,
        private readonly Collection $versions,
        private readonly VersionStanding $standing,
    ) {
        parent::__construct($version);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->version->id,
            ...$this->standing->of($this->version, $this->versions),
            'rules' => $this->version->rules()->toArray(),
        ];
    }
}
