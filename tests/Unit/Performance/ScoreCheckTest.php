<?php

declare(strict_types=1);

namespace Tests\Unit\Performance;

use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Models\PerformanceScore;
use App\Modules\Performance\Support\Proposal;
use App\Modules\Performance\Support\ScoreCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScoreCheckTest extends TestCase
{
    private const MISSING = 'أدخل درجة هذا المعيار أو اختر «غير متاح».';

    private const REASON = 'السبب مطلوب.';

    private const SCORE_REASON = 'السبب مطلوب لهذه الدرجة.';

    private const DIFFERS = 'الدرجة تخالف المقترح (4)، فالسبب مطلوب.';

    private const MOVED = 'صار المقترح (4) بعد حفظ المسودة. راجع الدرجة ثم احفظها من جديد.';

    /** @return array<string, array{0: Criterion, 1: ?int, 2: bool, 3: ?string, 4: ?int, 5: ?string, 6?: ?int}> criterion, score, not available, reason, proposed now, violation, proposed when drafted if it was another */
    public static function cases(): array
    {
        return [
            'nothing entered'                       => [Criterion::Quality, null, false, null, null, self::MISSING],
            'a reason alone'                        => [Criterion::Quality, null, false, 'سبب', null, self::MISSING],
            'tasks not available'                   => [Criterion::Tasks, null, true, 'سبب', 4, 'لا يُختار «غير متاح» لمعيار المهام.'],
            'not available without a reason'        => [Criterion::Safety, null, true, null, null, self::REASON],
            'not available, a reason of spaces'     => [Criterion::Safety, null, true, '   ', null, self::REASON],
            'not available with a reason'           => [Criterion::Safety, null, true, 'عمل مكتبي', null, null],
            'attendance not available, with reason' => [Criterion::Attendance, null, true, 'جهاز معطل', 4, null],
            'the proposal confirmed'                => [Criterion::Tasks, 4, false, null, 4, null],
            'a proposed five confirmed'             => [Criterion::Tasks, 5, false, null, 5, null],
            'a proposed one confirmed'              => [Criterion::Attendance, 1, false, null, 1, null],
            'the proposal changed, no reason'       => [Criterion::Tasks, 3, false, null, 4, self::DIFFERS],
            'the proposal changed, spaces'          => [Criterion::Tasks, 3, false, "\n ", 4, self::DIFFERS],
            'the proposal changed with a reason'    => [Criterion::Tasks, 3, false, 'سبب', 4, null],
            'a reason for an older proposal'        => [Criterion::Tasks, 3, false, 'سبب', 4, self::MOVED, 5],
            'a reason from before there was one'    => [Criterion::Attendance, 3, false, 'سبب', 4, self::MOVED, 0],
            'the score the proposal moved to'       => [Criterion::Tasks, 4, false, 'سبب', 4, null, 5],
            'the proposal gone, with a reason'      => [Criterion::Attendance, 3, false, 'سبب', null, null, 5],
            'one without a reason'                  => [Criterion::Quality, 1, false, null, null, self::SCORE_REASON],
            'two without a reason'                  => [Criterion::Quality, 2, false, null, null, self::SCORE_REASON],
            'three without a reason'                => [Criterion::Quality, 3, false, null, null, null],
            'four without a reason'                 => [Criterion::Quality, 4, false, null, null, null],
            'five without a reason'                 => [Criterion::Quality, 5, false, null, null, self::SCORE_REASON],
            'five with a reason'                    => [Criterion::Quality, 5, false, 'سبب', null, null],
            'attendance unproposed, five'           => [Criterion::Attendance, 5, false, null, null, self::SCORE_REASON],
        ];
    }

    #[DataProvider('cases')]
    public function test_each_case(Criterion $criterion, ?int $score, bool $notAvailable, ?string $reason, ?int $proposed, ?string $violation, ?int $drafted = null): void
    {
        $draft = (new PerformanceScore)->forceFill(['score' => $score, 'not_available' => $notAvailable, 'reason' => $reason, 'proposed' => $drafted === 0 ? null : $drafted ?? $proposed]);
        $proposal = in_array($criterion, [Criterion::Tasks, Criterion::Attendance], true) ? new Proposal($proposed, []) : null;

        $this->assertSame($violation, ScoreCheck::violation($criterion, $draft, $proposal));
    }

    public function test_no_draft_at_all(): void
    {
        $this->assertSame(self::MISSING, ScoreCheck::violation(Criterion::Quality, null, null));
    }
}
