<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Support\WorkPeriod;
use App\Modules\HR\Support\WorkPeriods;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A person's periods of work, and the days between them (end-of-service design §10). */
class WorkPeriodsTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    /** @return list<array{0: ?string, 1: ?string}> */
    private function dates(WorkPeriods $periods): array
    {
        return array_map(static fn (WorkPeriod $one): array => [$one->from, $one->to], $periods->all());
    }

    public function test_the_days_between(): void
    {
        $employee = $this->returned('2026-03-31', '2026-05-10');
        $periods = WorkPeriods::of($employee);

        $this->assertSame([['2020-01-01', '2026-03-31'], ['2026-05-10', null]], $this->dates($periods));
        $this->assertSame('2026-03-31', $periods->previousEnd());
        $this->assertSame([$employee->id => [['from' => '2026-04-01', 'to' => '2026-05-09']]], WorkPeriods::gapsOf([$employee->id, $this->leaver()->id]));
        $this->assertSame(['from' => '2026-03-01', 'to' => '2026-05-31', 'days' => 31 + 22], $periods->within('2026-03-01', '2026-05-31'));
        $this->assertNull($periods->within('2026-04-01', '2026-04-30'));
    }

    public function test_three_periods(): void
    {
        $employee = $this->returned('2024-03-31', '2025-01-01');
        $second = $this->leftOn($employee, '2025-06-30');
        $periods = WorkPeriods::of($employee);

        $this->assertSame([['2020-01-01', '2024-03-31'], ['2025-01-01', '2025-06-30']], $this->dates($periods));
        $this->assertSame('2024-03-31', $periods->previousEnd(), 'the second is still the present one');
        $this->assertNull($periods->after($second));

        $this->backOn($employee, '2026-02-01');
        $periods = WorkPeriods::of($employee);
        [$first] = $employee->pastPeriods->all();

        $this->assertSame([['2020-01-01', '2024-03-31'], ['2025-01-01', '2025-06-30'], ['2026-02-01', null]], $this->dates($periods));
        $this->assertSame('2025-06-30', $periods->previousEnd());
        $this->assertSame(['2025-01-01', '2026-02-01'], [$periods->after($first), $periods->after($second)]);
        $gaps = WorkPeriods::gapsOf([$employee->id])[$employee->id];
        $this->assertSame([['from' => '2024-04-01', 'to' => '2024-12-31'], ['from' => '2025-07-01', 'to' => '2026-01-31']], $gaps);
        $this->assertSame(
            [false, true, true, false, false, true],
            array_map(static fn (string $day): bool => WorkPeriods::inGap($gaps, $day), ['2024-03-31', '2024-04-01', '2024-12-31', '2025-01-01', '2025-06-30', '2026-01-31']),
        );
    }

    public function test_someone_who_never_left(): void
    {
        $employee = $this->leaver();
        $this->assertSame([['2020-01-01', null]], $this->dates(WorkPeriods::of($employee)));
        $this->assertNull(WorkPeriods::of($employee)->previousEnd());

        $this->separationOf($employee, '2026-03-10');
        $this->assertSame(['from' => '2026-03-01', 'to' => '2026-03-10', 'days' => 10], WorkPeriods::of($employee)->within('2026-03-01', '2026-03-31'));
        $this->assertSame([], WorkPeriods::gapsOf([$employee->id]));
    }

    public function test_who_left_with_no_last_day(): void
    {
        $employee = $this->leaver(['status' => EmployeeStatus::Terminated]);

        $this->assertSame([['2020-01-01', null]], $this->dates(WorkPeriods::of($employee)));
        $this->assertNull(WorkPeriods::of($employee)->within('2026-03-01', '2026-03-31'));
    }

    public function test_a_return_the_next_day(): void
    {
        $employee = $this->returned('2026-03-15', '2026-03-16');

        $this->assertSame([], WorkPeriods::gapsOf([$employee->id]));
        $this->assertSame(['from' => '2026-03-01', 'to' => '2026-03-31', 'days' => 31], WorkPeriods::of($employee)->within('2026-03-01', '2026-03-31'));
    }

    public function test_who_was_employed_between(): void
    {
        $returner = $this->returned('2026-03-31', '2026-05-10');
        $twice = $this->returned('2025-02-28', '2025-06-01');
        $this->leftOn($twice, '2025-06-30');
        $this->leaver(['hire_date' => '2026-06-01']);
        $between = static fn (string $from, string $to): array => Employee::query()->employedBetween($from, $to)->orderBy('id')->pluck('id')->all();

        $this->assertSame([$returner->id], $between('2026-03-01', '2026-03-31'));
        $this->assertSame([$returner->id], $between('2026-03-01', '2026-05-31'));
        $this->assertSame([], $between('2026-04-01', '2026-04-30'));
        $this->assertSame([$returner->id, $twice->id], $between('2025-01-01', '2025-12-31'), 'each once');
        $this->assertSame([$returner->id], $between('2025-04-01', '2025-04-30'));
    }

    public function test_one_query_when_nobody_has_returned(): void
    {
        $ids = [$this->leaver()->id, $this->leaver()->id];
        DB::enableQueryLog();
        WorkPeriods::gapsOf($ids);

        $this->assertCount(1, DB::getQueryLog());
    }
}
