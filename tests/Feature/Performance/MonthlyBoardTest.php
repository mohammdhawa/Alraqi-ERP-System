<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** The monthly board (evaluation design §13, P16; plan R10): attendance and tasks as the evaluation counts them, live, and no score. */
class MonthlyBoardTest extends TestCase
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

    public function test_the_board_shows_figures_and_no_score(): void
    {
        $this->attend($this->people['staff'], except: ['2027-03-02', '2027-03-03'], from: '2027-03-01', to: '2027-03-31');
        $this->attendDuty($this->people['staff'], '2027-03-03', late: 30);
        $this->dueTask($this->people['staff'], '2027-03-04', doneOn: '2027-03-04');
        $this->publish('staff');

        $response = $this->board('headA1', '2027-03')->assertOk()
            ->assertJsonPath('data.month', '2027-03')
            ->assertJsonPath('data.counted_to', '2027-03-31');
        $this->assertSame(['staff', 'staff2'], $this->namesOn($response));
        $staff = $this->rowOf($response, 'staff');
        $this->assertSame(['id' => $this->units['a1']->id, 'name' => 'وحدة A1'], $staff['unit']);
        $this->assertSame(['scheduled_days' => 27, 'leave_days' => 0, 'absences' => 1, 'late' => 1, 'early' => 0, 'missing_checkouts' => 0], $staff['attendance']);
        $this->assertSame(['counted' => 1, 'on_time' => 1, 'late' => 0, 'not_done' => 0, 'upcoming' => 0], $staff['tasks']);
        $this->assertSame(['employee', 'unit', 'from', 'to', 'attendance', 'tasks'], array_keys($staff));
        $this->assertStringNotContainsString('score', $response->getContent());
        $this->assertStringNotContainsString('proposed', $response->getContent());
        $this->assertStringNotContainsString('result', $response->getContent());
        $response->assertJsonPath('data.totals.people', 2)->assertJsonPath('data.totals.absences', 28);
    }

    public function test_the_board_counts_only_their_own_days(): void
    {
        $this->people['late'] = $this->person($this->units['a1'], ['hire_date' => '2027-03-20']);
        $this->people['gone'] = $this->person($this->units['a1'], ['termination_date' => '2027-03-10', 'status' => EmployeeStatus::Terminated]);
        $this->people['before'] = $this->person($this->units['a1'], ['hire_date' => '2027-04-01']);
        $this->people['earlier'] = $this->person($this->units['a1'], ['termination_date' => '2027-02-27', 'status' => EmployeeStatus::Terminated]);
        // A deletion proves no departure, nor a status without a last day: neither is on the board.
        $this->people['deleted'] = $this->person($this->units['a1']);
        Employee::findOrFail($this->people['deleted']->id)->delete();
        $this->people['undated'] = $this->person($this->units['a1'], ['status' => EmployeeStatus::Terminated]);
        $this->people['left'] = $this->person($this->units['a1'], ['termination_date' => '2027-03-10', 'status' => EmployeeStatus::Terminated]);
        Employee::findOrFail($this->people['left']->id)->delete();

        $response = $this->board('headA1', '2027-03')->assertOk();
        $this->assertSame(['gone', 'late', 'left', 'staff', 'staff2'], $this->namesOn($response));
        $this->assertSame(['2027-03-20', '2027-03-31', 11, 11], $this->span($response, 'late'));
        $this->assertSame(['2027-03-01', '2027-03-10', 9, 9], $this->span($response, 'gone'));
    }

    public function test_the_board_places_by_todays_unit(): void
    {
        Employee::findOrFail($this->people['staff']->id)->update(['department_id' => $this->units['b']->id]);

        $this->assertSame(['staff2'], $this->namesOn($this->board('headA1', '2027-03')));
        $this->assertSame(['staff'], $this->namesOn($this->board('headB', '2027-03')));
        $gm = $this->board('gm', '2027-03');
        $this->assertSame($this->units['b']->id, $this->rowOf($gm, 'headB')['unit']['id']);
        $this->assertSame($this->units['b']->id, $this->rowOf($gm, 'staff')['unit']['id']);
        $this->assertNotContains('gm', $this->namesOn($gm));
    }

    public function test_this_month_counts_the_days_so_far(): void
    {
        $this->dueTask($this->people['staff'], '2027-04-20');

        $response = $this->board('headA1', '2027-04')->assertOk()->assertJsonPath('data.counted_to', '2027-04-03');
        $staff = $this->rowOf($response, 'staff');
        $this->assertSame(['2027-04-01', '2027-04-03', 2], [$staff['from'], $staff['to'], $staff['attendance']['scheduled_days']]);
        $this->assertSame(1, $staff['tasks']['upcoming']);

        $this->board('headA1', '2027-05')->assertUnprocessable()->assertJsonPath('errors.month.0', 'لا تُعرض لوحة شهر لم يبدأ.');
        $this->board('headA1', '2027-13')->assertUnprocessable()->assertJsonValidationErrors(['month']);
        $this->board('staff', '2027-03')->assertForbidden()->assertJsonPath('message', 'لا يمكنك الاطلاع على تقارير الأداء.');
    }

    public function test_a_scope_reaches_a_manager_where_they_are_placed(): void
    {
        $this->grant($this->user('clerk1'), 'performance.reports.view', $this->units['bod']);
        $this->assertSame([], $this->namesOn($this->board('clerk1', '2027-03')));

        $this->grant($this->user('clerk2'), 'performance.reports.view', $this->units['b']);
        $this->assertSame(['headB'], $this->namesOn($this->board('clerk2', '2027-03')));
    }

    public function test_the_board_narrows_by_unit_and_person(): void
    {
        $this->assertSame(['headA1', 'staff', 'staff2'], $this->namesOn($this->board('gm', '2027-03', ['department_id' => $this->units['a1']->id])));
        $this->assertSame(['headB'], $this->namesOn($this->board('gm', '2027-03', ['department_id' => $this->units['b']->id])));
        $this->assertSame(['staff2'], $this->namesOn($this->board('gm', '2027-03', ['employee_id' => $this->people['staff2']->id])));
        $this->assertSame([], $this->namesOn($this->board('headA1', '2027-03', ['employee_id' => $this->people['clerk1']->id])));
    }

    public function test_the_board_costs_the_same_for_ten_and_for_sixteen(): void
    {
        $ten = $this->queries();
        foreach (range(1, 6) as $more) {
            $this->person($this->units['hrp']);
        }

        $this->assertSame($ten, $this->queries());
    }

    /** @param  array<string, mixed>  $filters */
    private function board(string $as, string $month, array $filters = []): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson('/api/performance/monthly?'.http_build_query(['month' => $month] + $filters));
    }

    /** @return list<?string> */
    private function namesOn(TestResponse $response): array
    {
        $names = array_map(fn (array $row): ?string => $this->nameOf($row['employee']['id']), $response->assertOk()->json('data.people'));
        sort($names);

        return $names;
    }

    /** @return array<string, mixed> */
    private function rowOf(TestResponse $response, string $person): array
    {
        return collect($response->json('data.people'))->firstWhere('employee.id', $this->people[$person]->id);
    }

    /** @return array{string, string, int, int} from, to, the days owed and the days absent */
    private function span(TestResponse $response, string $person): array
    {
        $row = $this->rowOf($response, $person);

        return [$row['from'], $row['to'], $row['attendance']['scheduled_days'], $row['attendance']['absences']];
    }

    private function queries(): int
    {
        $this->board('gm', '2027-03')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->board('gm', '2027-03')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
