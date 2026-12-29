<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Services\Reports\ResultRows;
use App\Modules\Performance\Support\ReportPeriod;
use App\Modules\Performance\Support\ResultRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** A report's rows (plan R3, R5, R7): read from the version that stands, never from the scores worked on. */
class ResultRowsTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRoute();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    public function test_rows_follow_the_version_that_stands(): void
    {
        $this->publish('staff');
        $this->publish('staff2', result: 40.0);
        $this->reopen('staff');
        $this->withdraw('staff2');

        $rows = $this->rowsOf('headA1');
        $this->assertSame([['staff', 'issued', 80.0], ['staff2', 'not_issued', null]], $this->summary($rows));
        $this->assertSame(NotIssuedReason::NotEnoughCriteria, $rows[1]->notIssuedReason);
        $this->assertSame([['headA1', 'pending', null]], $this->summary($this->rowsOf('headA', only: 'headA1')));

        // Worked on again with nothing standing: still not issued, for the last closing's reason.
        $this->reopen('staff2');
        $this->assertSame([['staff2', 'not_issued', null]], $this->summary($this->rowsOf('headA1', only: 'staff2')));
        $this->assertSame(NotIssuedReason::NotEnoughCriteria, $this->rowsOf('headA1', only: 'staff2')[0]->notIssuedReason);
    }

    public function test_a_row_reads_the_snapshot_not_the_tables(): void
    {
        $this->publish('staff');
        $this->evaluationOf('staff')->scores()->update(['score' => 1]);
        $this->evaluationOf('staff')->update(['scheduled_days' => 1]);

        $row = $this->rowsOf('headA1')[0];
        $this->assertSame([80.0, 4.0, 'وحدة A1', 1], [$row->result, $row->criteria[4], $row->unit?->name, $row->quarter->number]);
        $this->assertSame(['scheduled_days', 'leave_days', 'absences', 'late', 'early', 'missing_checkouts'], array_keys($row->attendance));
        $this->assertSame(77, $row->attendance['scheduled_days']);
        $this->assertSame(['counted', 'on_time', 'late', 'not_done'], array_keys($row->tasks));
    }

    public function test_the_period_and_the_filters_narrow_the_rows(): void
    {
        $this->assertSame([], $this->rows('gm', new ReportPeriod(2027, 2))->all());
        $this->assertSame([], $this->rows('gm', new ReportPeriod(2026, null))->all());
        $this->assertCount(9, $this->rows('gm', new ReportPeriod(2027, null)));
        $this->assertSame(['headA1', 'staff', 'staff2'], $this->names($this->rows('gm', new ReportPeriod(2027, 1), ['department_id' => $this->units['a1']->id])));
        $this->assertSame(['headA', 'headA1', 'staff', 'staff2'], $this->names($this->rows('gm', new ReportPeriod(2027, 1), ['department_id' => $this->units['a']->id])));
        $this->assertSame([], $this->names($this->rows('headA1', new ReportPeriod(2027, 1), ['employee_id' => $this->people['clerk1']->id])));
    }

    public function test_rows_cost_the_same_for_two_and_for_six(): void
    {
        $this->publish('staff');
        $this->publish('staff2');
        $two = $this->queries();

        foreach (['headA1', 'clerk1', 'clerk2', 'headPerf'] as $person) {
            $this->publish($person);
        }

        $this->assertSame($two, $this->queries());
    }

    private function reopen(string $person): void
    {
        $evaluation = $this->evaluationOf($person);
        $evaluation->update(['status' => EvaluationStatus::Entry]);
        $evaluation->record(PerformanceEventType::Reopened, $this->user('hrHead'), ['reason' => 'صُحّحت بيانات الربع']);
    }

    /** Closed as not issued by المدير العام's batch, as `EvaluationRoute::settle()` leaves it. */
    private function withdraw(string $person): void
    {
        $evaluation = $this->evaluationOf($person);
        $evaluation->currentVersion->update(['withdrawn_at' => now()]);
        $evaluation->update(['status' => EvaluationStatus::NotIssued, 'not_issued_reason' => NotIssuedReason::NotEnoughCriteria]);
        $evaluation->record(PerformanceEventType::NotIssued, $this->user('gm'), ['reason' => NotIssuedReason::NotEnoughCriteria->value]);
    }

    /** @return Collection<int, ResultRow> */
    private function rowsOf(string $as, ?string $only = null): Collection
    {
        return $this->rows($as, new ReportPeriod(2027, 1), $only === null ? [] : ['employee_id' => $this->people[$only]->id]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, ResultRow>
     */
    private function rows(string $as, ReportPeriod $period, array $filters = []): Collection
    {
        return app(ResultRows::class)->for($this->user($as), $period, $filters);
    }

    /**
     * @param  Collection<int, ResultRow>  $rows
     * @return list<array{?string, string, ?float}>
     */
    private function summary(Collection $rows): array
    {
        return $rows->map(fn (ResultRow $row): array => [$this->nameOf($row->employee->id), $row->state, $row->result])->values()->all();
    }

    /**
     * @param  Collection<int, ResultRow>  $rows
     * @return list<?string>
     */
    private function names(Collection $rows): array
    {
        return $rows->map(fn (ResultRow $row): ?string => $this->nameOf($row->employee->id))->sort()->values()->all();
    }

    /** Read twice: the first warms the permission cache. */
    private function queries(): int
    {
        $this->rows('gm', new ReportPeriod(2027, 1));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->rows('gm', new ReportPeriod(2027, 1));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
