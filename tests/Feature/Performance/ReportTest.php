<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Services\Reports\PerformanceReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** The evaluation's reports (evaluation design §13; plan R1–R12): on screen, from approved versions only. */
class ReportTest extends TestCase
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

    public function test_the_individual_report(): void
    {
        $this->publish('staff');
        $this->secondQuarter(['staff' => 3]);

        $response = $this->report('headA1', 'individual', ['employee_id' => $this->id('staff'), 'year' => 2027])->assertOk()
            ->assertJsonPath('data.report', 'individual')
            ->assertJsonPath('data.period', ['year' => 2027, 'quarter' => null, 'label' => '2027'])
            ->assertJsonPath('data.employee.id', $this->id('staff'))
            ->assertJsonCount(2, 'data.quarters')
            ->assertJsonPath('data.quarters.0.criteria.0', ['criterion' => 1, 'label' => Criterion::Attendance->label(), 'score' => 4])
            ->assertJsonPath('data.quarters.0.attendance.scheduled_days', 77)
            ->assertJsonPath('data.quarters.1.result', '60.0')
            ->assertJsonPath('data.annual', ['result' => '70.0', 'band' => 3, 'band_label' => 'جيد', 'quarters' => 2]);
        $this->assertSame([
            'year' => 2027, 'quarter' => 1, 'label' => 'الربع الأول 2027', 'state' => 'issued', 'result' => '80.0', 'band' => 2, 'band_label' => 'جيد جداً',
            'not_issued_reason' => null, 'unit' => ['id' => $this->units['a1']->id, 'name' => 'وحدة A1'], 'training_need' => null,
        ], Arr::only($response->json('data.quarters.0'), ['year', 'quarter', 'label', 'state', 'result', 'band', 'band_label', 'not_issued_reason', 'unit', 'training_need']));
        $this->assertSame(['scheduled_days', 'leave_days', 'absences', 'late', 'early', 'missing_checkouts'], array_keys($response->json('data.quarters.0.attendance')));
        $this->assertSame(['counted', 'on_time', 'late', 'not_done', 'on_time_rate'], array_keys($response->json('data.quarters.0.tasks')));
        $this->assertStringNotContainsString('سبب الدرجة', $response->getContent());

        // One quarter: no annual result. Pending: not shown.
        $this->report('headA1', 'individual', ['employee_id' => $this->id('staff'), 'year' => 2027, 'quarter' => 2])->assertOk()
            ->assertJsonCount(1, 'data.quarters')->assertJsonPath('data.annual', null);
        $this->report('headA1', 'individual', ['employee_id' => $this->id('staff2'), 'year' => 2027])->assertOk()
            ->assertJsonPath('data.quarters', [])->assertJsonPath('data.annual', null);
    }

    public function test_someone_out_of_reach_or_oneself_is_refused(): void
    {
        $this->publish('headA1');

        $this->report('headA1', 'individual', ['employee_id' => $this->id('headA1'), 'year' => 2027])->assertForbidden();
        $this->report('headB', 'individual', ['employee_id' => $this->id('staff'), 'year' => 2027])->assertForbidden();
        $this->report('headB', 'periods', ['employee_id' => $this->id('staff'), 'from_year' => 2027, 'to_year' => 2027])->assertForbidden();
        $this->report('staff', 'individual', ['employee_id' => $this->id('staff2'), 'year' => 2027])->assertForbidden()
            ->assertJsonPath('message', 'لا يمكنك الاطلاع على تقارير الأداء.');
        $this->report('headA', 'individual', ['employee_id' => $this->id('headA1'), 'year' => 2027])->assertOk()
            ->assertJsonPath('data.quarters.0.result', '80.0');
    }

    public function test_between_periods(): void
    {
        $this->publish('staff');
        $this->publish('staff2', 5);
        $this->secondQuarter(['staff' => 3, 'staff2' => 4]);

        $this->report('headA1', 'periods', ['department_id' => $this->units['a1']->id, 'from_year' => 2027, 'to_year' => 2027])->assertOk()
            ->assertJsonPath('data.period', ['from_year' => 2027, 'to_year' => 2027])
            ->assertJsonPath('data.quarters', [
                ['year' => 2027, 'quarter' => 1, 'label' => 'الربع الأول 2027', 'issued' => 2, 'not_issued' => 0, 'average' => '90.0'],
                ['year' => 2027, 'quarter' => 2, 'label' => 'الربع الثاني 2027', 'issued' => 2, 'not_issued' => 0, 'average' => '70.0'],
            ])
            ->assertJsonPath('data.years', [['year' => 2027, 'people' => 2, 'average' => '80.0']]);

        $this->report('headA1', 'periods', ['employee_id' => $this->id('staff'), 'from_year' => 2026, 'to_year' => 2027])->assertOk()
            ->assertJsonPath('data.employee.id', $this->id('staff'))
            ->assertJsonPath('data.years', [['year' => 2027, 'people' => 1, 'average' => '70.0']]);
    }

    public function test_reports_are_validated(): void
    {
        $this->report('gm', 'individual', ['year' => 2027])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
        $this->report('gm', 'company', [])->assertUnprocessable()->assertJsonValidationErrors(['year']);
        $this->report('gm', 'company', ['year' => 2027, 'quarter' => 5])->assertUnprocessable()->assertJsonValidationErrors(['quarter']);
        $this->report('gm', 'periods', ['employee_id' => $this->id('staff'), 'department_id' => $this->units['a']->id, 'from_year' => 2026, 'to_year' => 2031])
            ->assertUnprocessable()->assertJsonValidationErrors(['to_year', 'department_id']);
        $this->report('gm', 'periods', ['from_year' => 2027, 'to_year' => 2026])->assertUnprocessable()->assertJsonValidationErrors(['to_year', 'employee_id']);
        $this->report('gm', 'salaries', ['year' => 2027])->assertNotFound();
    }

    public function test_unit_indicators(): void
    {
        $this->publish('staff');
        $this->publish('staff2', 5);
        $this->publish('headA1', 3);

        $units = collect($this->report('headA', 'units', ['year' => 2027, 'quarter' => 1])->assertOk()->json('data.units'))->keyBy('unit.id');
        $this->assertSame([$this->units['a']->id, $this->units['a1']->id], $units->keys()->all());
        $a1 = $units[$this->units['a1']->id];
        $this->assertSame(['evaluated' => 3, 'issued' => 3, 'pending' => 0, 'average' => '80.0'], Arr::only($a1['own'], ['evaluated', 'issued', 'pending', 'average']));
        $this->assertSame(['id' => $this->units['a1']->id, 'name' => 'وحدة A1', 'parent_id' => $this->units['a']->id, 'dissolved' => false], Arr::only($a1['unit'], ['id', 'name', 'parent_id', 'dissolved']));
        $this->assertSame('4.00', $a1['own']['criteria'][4]);
        $this->assertSame([0, 3], [$units[$this->units['a']->id]['own']['evaluated'], $units[$this->units['a']->id]['subtree']['issued']]);
        $this->assertSame([1 => 1, 2 => 1, 3 => 1, 4 => 0, 5 => 0], $units[$this->units['a']->id]['subtree']['bands']);

        // A manager of the section alone: their section only, not the tree above it.
        $this->assertSame([$this->units['a1']->id], array_column(array_column($this->report('headA1', 'units', ['year' => 2027, 'quarter' => 1])->json('data.units'), 'unit'), 'id'));
    }

    public function test_a_year_reads_annual_results(): void
    {
        $this->publish('staff');
        $this->publish('staff2', 5);
        $this->secondQuarter(['staff' => 3]);

        $a1 = collect($this->report('headA1', 'units', ['year' => 2027])->json('data.units'))->firstWhere('unit.id', $this->units['a1']->id);
        // staff 70.0 of two quarters, staff2 100.0 of one; each quarter evaluated counts.
        $this->assertSame(['evaluated' => 4, 'issued' => 3, 'average' => '85.0', 'bands' => [1 => 1, 2 => 0, 3 => 1, 4 => 0, 5 => 0]], Arr::only($a1['own'], ['evaluated', 'issued', 'average', 'bands']));
    }

    public function test_totals_leave_the_reader_out(): void
    {
        $this->publish('hrHead');
        $this->publish('clerk1', 5);

        $this->assertSame(1, $this->report('hrHead', 'company', ['year' => 2027, 'quarter' => 1])->json('data.totals.issued'));
        $this->assertSame(2, $this->report('gm', 'company', ['year' => 2027, 'quarter' => 1])->json('data.totals.issued'));
        $this->assertSame('100.0', $this->report('hrHead', 'units', ['year' => 2027, 'quarter' => 1])->json('data.units.0.subtree.average'));
    }

    public function test_the_company(): void
    {
        $this->publish('staff');
        $this->publish('headB', 5);
        $this->evaluationOf('clerk1')->update(['status' => EvaluationStatus::NotIssued, 'not_issued_reason' => NotIssuedReason::NotEnoughDays]);

        $response = $this->report('gm', 'company', ['year' => 2027, 'quarter' => 1])->assertOk()
            ->assertJsonPath('data.totals.evaluated', 9)
            ->assertJsonPath('data.totals.issued', 2)
            ->assertJsonPath('data.totals.pending', 6)
            ->assertJsonPath('data.totals.average', '90.0')
            ->assertJsonPath('data.totals.not_issued', [1 => 0, 2 => 0, 3 => 1, 4 => 0])
            ->assertJsonPath('data.reasons', [['value' => 3, 'label' => 'أيام العمل أقل من الحد الأدنى', 'count' => 1]]);
        $divisions = collect($response->json('data.divisions'))->keyBy('division.id');
        $this->assertEqualsCanonicalizing([$this->units['a']->id, $this->units['b']->id, $this->units['hr']->id], $divisions->keys()->all());
        $this->assertSame([4, 1, '80.0'], [$divisions[$this->units['a']->id]['evaluated'], $divisions[$this->units['a']->id]['issued'], $divisions[$this->units['a']->id]['average']]);
    }

    public function test_top_performers(): void
    {
        $this->publish('staff2', result: 95.0);
        $this->publish('staff', result: 91.0);
        $this->publish('headA1', result: 89.9);
        $this->secondQuarter(['staff2' => 92.0, 'staff' => 70.0]);

        $this->assertSame([[$this->id('staff2'), '95.0'], [$this->id('staff'), '91.0']], $this->top(['year' => 2027, 'quarter' => 1]));
        $this->assertSame([[$this->id('staff2'), '93.5']], $this->top(['year' => 2027]));
        $this->report('gm', 'top', ['year' => 2027])->assertJsonPath('data.people.0.quarters', 2)
            ->assertJsonPath('data.people.0.unit', ['id' => $this->units['a1']->id, 'name' => 'وحدة A1']);
    }

    public function test_a_quarter_keeps_its_units(): void
    {
        $this->publish('staff');
        Employee::findOrFail($this->id('staff'))->update(['department_id' => $this->units['b']->id]);
        $this->units['a1']->delete();

        $units = $this->report('gm', 'units', ['year' => 2027, 'quarter' => 1])->assertOk()->json('data.units');
        $issued = array_values(array_filter($units, static fn (array $unit): bool => $unit['own']['issued'] > 0));
        $this->assertSame([[$this->units['a1']->id, 'وحدة A1', true, 1]], array_map(static fn (array $unit): array => [$unit['unit']['id'], $unit['unit']['name'], $unit['unit']['dissolved'], $unit['own']['issued']], $issued));
    }

    public function test_attendance_as_the_result_read_it(): void
    {
        $this->attend($this->people['staff'], except: ['2027-01-04', '2027-01-05']);
        $this->attend($this->people['staff2'], except: ['2027-01-04']);
        $this->publish('staff');
        $this->publish('staff2');
        $this->attendDuty($this->people['staff'], '2027-01-04');

        $figures = ['scheduled_days' => 77, 'leave_days' => 0, 'absences' => 2, 'late' => 0, 'early' => 0, 'missing_checkouts' => 0];
        $this->report('headA1', 'attendance', ['year' => 2027, 'quarter' => 1])->assertOk()
            ->assertJsonPath('data.people.0.employee.id', $this->id('staff'))
            ->assertJsonPath('data.people.0.attendance', $figures)
            ->assertJsonPath('data.people.0.quarters', 1)
            ->assertJsonPath('data.units.0.unit.id', $this->units['a1']->id)
            ->assertJsonPath('data.units.0.people', 2)
            ->assertJsonPath('data.units.0.attendance.absences', 3)
            ->assertJsonPath('data.totals', ['people' => 2, 'scheduled_days' => 154, 'leave_days' => 0, 'absences' => 3, 'late' => 0, 'early' => 0, 'missing_checkouts' => 0]);
    }

    public function test_a_result_without_attendance_is_not_counted_in_it(): void
    {
        $this->publish('staff');
        $this->publish('staff2');
        $kept = $this->evaluationOf('staff2')->currentVersion;
        $snapshot = $kept->snapshot;
        $snapshot['criteria'] = array_values(array_filter($snapshot['criteria'], static fn (array $criterion): bool => $criterion['criterion'] !== 1));
        $kept->update(['snapshot' => $snapshot]);

        $this->report('headA1', 'attendance', ['year' => 2027, 'quarter' => 1])->assertOk()
            ->assertJsonCount(1, 'data.people')
            ->assertJsonPath('data.people.0.employee.id', $this->id('staff'))
            ->assertJsonPath('data.totals.people', 1);
    }

    public function test_tasks_planned_and_done(): void
    {
        $this->tasksOnTime($this->people['staff'], 4);
        $this->publish('staff');
        $this->publish('staff2');

        $response = $this->report('headA1', 'tasks', ['year' => 2027, 'quarter' => 1])->assertOk()
            ->assertJsonPath('data.people.0.tasks', ['counted' => 4, 'on_time' => 4, 'late' => 0, 'not_done' => 0, 'on_time_rate' => 100])
            ->assertJsonPath('data.totals', ['people' => 2, 'counted' => 4, 'on_time' => 4, 'late' => 0, 'not_done' => 0, 'on_time_rate' => 100]);
        $this->assertSame([0, null], [$response->json('data.people.1.tasks.counted'), $response->json('data.people.1.tasks.on_time_rate')]);
    }

    public function test_training_needs(): void
    {
        $this->toApproval('staff');
        $this->evaluationOf('staff')->update(['training_need' => 'دورة في الأرشفة']);
        $this->publish('staff');
        $this->publish('staff2');

        $this->report('headA', 'training', ['year' => 2027, 'quarter' => 1])->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.units.0.unit.id', $this->units['a1']->id)
            ->assertJsonPath('data.units.0.people', [[
                'employee' => ['id' => $this->id('staff'), 'full_name' => $this->people['staff']->full_name, 'employee_number' => $this->people['staff']->employee_number],
                'quarter' => 1, 'label' => 'الربع الأول 2027', 'training_need' => 'دورة في الأرشفة',
            ]]);
    }

    public function test_each_report_costs_the_same_for_three_and_for_nine(): void
    {
        foreach (['staff', 'staff2', 'headA1'] as $person) {
            $this->publish($person);
        }
        $three = $this->costs();

        foreach (['headA', 'headB', 'hrHead', 'headPerf', 'clerk1', 'clerk2'] as $person) {
            $this->publish($person);
        }

        $this->assertSame($three, $this->costs());
    }

    /** @return array<string, int> report → its queries, read once to warm the caches */
    private function costs(): array
    {
        $costs = [];
        foreach (PerformanceReports::REPORTS as $report) {
            $input = match ($report) {
                'individual' => ['year' => 2027, 'employee_id' => $this->id('staff')],
                'periods'    => ['from_year' => 2027, 'to_year' => 2027, 'department_id' => $this->units['ga']->id],
                default      => ['year' => 2027, 'quarter' => 1],
            };
            app(PerformanceReports::class)->run($report, $this->user('gm'), $input);
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(PerformanceReports::class)->run($report, $this->user('gm'), $input);
            DB::disableQueryLog();
            $costs[$report] = count(DB::getQueryLog());
        }

        return $costs;
    }

    /**
     * @param  array<string, mixed>  $period
     * @return list<array{int, string}>
     */
    private function top(array $period): array
    {
        return array_map(static fn (array $person): array => [$person['employee']['id'], $person['result']], $this->report('gm', 'top', $period)->assertOk()->json('data.people'));
    }

    /** @param  array<string, mixed>  $query */
    private function report(string $as, string $report, array $query): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/reports/{$report}?".http_build_query($query));
    }

    private function id(string $person): int
    {
        return $this->people[$person]->id;
    }
}
