<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Performance\Support\Quarter;

/** Which weights and rules a quarter uses, and which may still change (evaluation design §6; plan F3, F4). */
class PerformanceVersions
{
    public const CLOSED = 'بدأ إدخال دورة تعتمد هذه القيم، فلا تُعدَّل. أضف نسخة تسري من ربع لاحق.';

    /** The job title's template, else the default's, as of the quarter. */
    public function templateVersionFor(?int $jobTitleId, Quarter $quarter): PerformanceTemplateVersion
    {
        $template = $jobTitleId === null ? null : PerformanceTemplate::query()
            ->whereHas('jobTitles', static fn ($query) => $query->whereKey($jobTitleId))->first();
        $template ??= PerformanceTemplate::query()->where('is_default', true)->firstOrFail();

        return $template->versions()->whereDate('effective_from', '<=', $quarter->startsOn())->firstOrFail();
    }

    public function ruleVersionFor(Quarter $quarter): PerformanceRuleVersion
    {
        return PerformanceRuleVersion::query()
            ->whereDate('effective_from', '<=', $quarter->startsOn())
            ->orderByDesc('effective_from')->firstOrFail();
    }

    /**
     * The first day of the latest quarter whose entry has started: whatever
     * took effect on or before it is closed. Null = nothing started.
     */
    public function closedThrough(): ?string
    {
        return PerformanceCycle::query()->whereNotNull('entry_started_at')->orderByDesc('starts_on')->first()?->starts_on->toDateString();
    }

    /**
     * Refuse to add, change or delete a version a started cycle may use. Call
     * it inside the write's transaction: it locks the cycles it protects, so
     * a change and a start wait for each other.
     */
    public function assertOpen(string $effectiveFrom): void
    {
        $started = PerformanceCycle::query()->whereDate('starts_on', '>=', $effectiveFrom)
            ->lockForUpdate()->get()
            ->contains(static fn (PerformanceCycle $cycle): bool => $cycle->entry_started_at !== null);

        if ($started) {
            throw new PerformanceException(self::CLOSED);
        }
    }
}
