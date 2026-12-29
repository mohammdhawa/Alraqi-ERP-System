<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Models\PerformanceScore;

/**
 * Whether one criterion's draft may be submitted (evaluation design §9.1),
 * against the proposal as it stands now: a score confirmed before its figures
 * moved no longer equals it, and is asked for again (plan G8); so is one whose
 * reason was written against another proposal.
 */
final class ScoreCheck
{
    /** These are the judgements nobody should have to guess at. */
    private const EXPLAINED = [1, 2, 5];

    /** @return ?string what is wrong, or null */
    public static function violation(Criterion $criterion, ?PerformanceScore $draft, ?Proposal $proposal): ?string
    {
        $unexplained = trim((string) $draft?->reason) === '';
        $score = $draft?->score;
        $current = $proposal?->score;
        $moved = $current !== null && $score !== $current && $draft?->proposed !== $current;

        if ($draft?->not_available) {
            return match (true) {
                $criterion === Criterion::Tasks => 'لا يُختار «غير متاح» لمعيار المهام.',
                $unexplained                    => 'السبب مطلوب.',
                default                         => null,
            };
        }

        return match (true) {
            $score === null              => 'أدخل درجة هذا المعيار أو اختر «غير متاح».',
            ! $unexplained               => $moved ? "صار المقترح ({$current}) بعد حفظ المسودة. راجع الدرجة ثم احفظها من جديد." : null,
            $current !== null            => $score === $current ? null : "الدرجة تخالف المقترح ({$current})، فالسبب مطلوب.",
            in_array($score, self::EXPLAINED, true) => 'السبب مطلوب لهذه الدرجة.',
            default                      => null,
        };
    }
}
