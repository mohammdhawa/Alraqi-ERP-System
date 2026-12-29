<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use Illuminate\Support\Collection;

/** How a list of versions stands today: which is in force, and which may still change. */
final readonly class VersionStanding
{
    /**
     * @param  string  $today  the company's date
     * @param  ?string  $closedThrough  `PerformanceVersions::closedThrough()`
     */
    public function __construct(private string $today, private ?string $closedThrough) {}

    /**
     * @param  Collection<int, covariant PerformanceTemplateVersion|PerformanceRuleVersion>  $versions  the whole chain, newest first
     * @return array{effective_from: string, current: bool, editable: bool}
     */
    public function of(PerformanceTemplateVersion|PerformanceRuleVersion $version, Collection $versions): array
    {
        $from = $version->effective_from->toDateString();
        $current = $versions
            ->map(static fn (PerformanceTemplateVersion|PerformanceRuleVersion $one): string => $one->effective_from->toDateString())
            ->first(fn (string $date): bool => $date <= $this->today);

        return [
            'effective_from' => $from,
            'current'        => $from === $current,
            'editable'       => $this->closedThrough === null || $from > $this->closedThrough,
        ];
    }
}
