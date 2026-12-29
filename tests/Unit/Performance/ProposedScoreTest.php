<?php

declare(strict_types=1);

namespace Tests\Unit\Performance;

use App\Modules\Performance\Support\AttendanceFigures;
use App\Modules\Performance\Support\AttendanceScore;
use App\Modules\Performance\Support\PerformanceRules;
use App\Modules\Performance\Support\TaskScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProposedScoreTest extends TestCase
{
    /** @return array<int, array{int, int, int}> */
    public static function attendance(): array
    {
        return [[0, 0, 5], [0, 2, 5], [0, 3, 4], [1, 0, 4], [1, 5, 4], [2, 0, 3], [0, 9, 3], [3, 0, 2], [4, 0, 2], [0, 15, 2], [5, 0, 1], [0, 16, 1], [1, 10, 2]];
    }

    #[DataProvider('attendance')]
    public function test_attendance_takes_the_lower_column(int $absences, int $lateOrEarly, int $score): void
    {
        $figures = new AttendanceFigures($absences, late: $lateOrEarly, early: 0, missingCheckouts: 0, canRecord: true);

        $this->assertSame($score, AttendanceScore::of($figures, PerformanceRules::defaults()));
    }

    public function test_late_early_and_missing_checkouts_share_a_column(): void
    {
        $figures = new AttendanceFigures(0, late: 1, early: 1, missingCheckouts: 1, canRecord: true);

        $this->assertSame(3, $figures->lateOrEarly());
        $this->assertSame(4, AttendanceScore::of($figures, PerformanceRules::defaults()));
    }

    public function test_nothing_is_proposed_for_someone_who_cannot_record(): void
    {
        $this->assertNull(AttendanceScore::of(new AttendanceFigures(70, 0, 0, 0, canRecord: false), PerformanceRules::defaults()));
    }

    /** @return array<int, array{int, int, int, int}> */
    public static function tasks(): array
    {
        return [[19, 0, 20, 5], [14, 2, 16, 4], [17, 0, 20, 4], [7, 0, 10, 3], [5, 0, 10, 2], [49, 0, 100, 1], [0, 0, 3, 1]];
    }

    #[DataProvider('tasks')]
    public function test_tasks_follow_the_ratio(int $onTime, int $late, int $counted, int $score): void
    {
        $this->assertSame($score, TaskScore::of($onTime, $late, $counted, PerformanceRules::defaults()));
    }
}
