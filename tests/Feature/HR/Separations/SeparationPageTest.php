<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GET /api/hr/separations (end-of-service design §12, §13). */
class SeparationPageTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function named(string $first, array $with = []): Employee
    {
        return $this->leaver(['first_name' => $first, 'middle_name' => null, 'last_name' => 'سعيد', ...$with]);
    }

    /** @return list<string> the first names on the page, in order */
    private function names(string $query = ''): array
    {
        return array_map(
            static fn (string $name): string => explode(' ', $name)[0],
            $this->getJson('/api/hr/separations?'.$query)->assertOk()->json('data.*.employee.full_name'),
        );
    }

    private function task(Employee $assignee): void
    {
        Task::create(['title' => 'مهمة', 'assigned_by' => $this->approver()->id, 'assignee_id' => $assignee->id, 'due_date' => $this->day(5), 'original_due_date' => $this->day(5)]);
    }

    public function test_the_page(): void
    {
        $pending = $this->named('ثانٍ');
        $this->separationOf($pending, $this->day(9), ['status' => SeparationStatus::Pending]);
        $this->separationOf($this->named('أول'), $this->day(-2), ['status' => SeparationStatus::Pending]);
        $this->separationOf($this->named('معتمد'), $this->day(5));
        $closed = $this->named('أقدم', ['status' => EmployeeStatus::Terminated]);
        $this->separationOf($closed, $this->day(-20), ['status' => SeparationStatus::Closed, 'reason' => SeparationReason::Transfer, 'company' => 'أصل', 'handover' => [
            'tasks' => ['count' => 2, 'titles' => ['أ', 'ب']], 'approvals' => 1, 'documents' => 0, 'evaluations' => 0, 'to_settle' => 3,
        ]]);
        $this->separationOf($this->named('أحدث', ['status' => EmployeeStatus::Terminated]), $this->day(-10), ['status' => SeparationStatus::Closed]);
        $this->separationOf($this->named('مرفوض'), $this->day(5), ['status' => SeparationStatus::Rejected]);
        $this->separationOf($this->named('ملغى'), $this->day(5), ['status' => SeparationStatus::Cancelled]);
        $this->named('بلا', ['status' => EmployeeStatus::Terminated, 'termination_date' => $this->day(-400)]);
        $this->task($pending);
        $this->task($closed);   // since, and not on its snapshot
        $me = $this->hr();
        $this->separationOf($me->employee, $this->day(3));
        $this->separationOf($this->named('محذوف', ['status' => EmployeeStatus::Terminated]), $this->day(-1), ['status' => SeparationStatus::Closed])->employee->delete();

        $response = $this->getJson('/api/hr/separations')->assertOk();
        $this->assertSame(
            ['pending' => 2, 'approved' => 1, 'closed' => 2, 'rejected' => 1, 'cancelled' => 1, 'unrecorded' => 1],
            $response->json('counts'),
        );
        $this->assertSame(['أول', 'ثانٍ'], $this->names());
        $this->assertSame([-2, 9], $response->json('data.*.days_left'));
        $this->assertSame(['tasks' => 1, 'approvals' => 0, 'documents' => 0, 'evaluations' => 0, 'custody' => 0, 'to_settle' => 1], $response->json('data.1.open'));

        $this->assertSame(['معتمد'], $this->names('state=approved'));
        $this->assertSame(['أحدث', 'أقدم'], $this->names('state=closed'));
        $this->assertSame(['مرفوض'], $this->names('state=rejected'));
        $this->assertSame(['ملغى'], $this->names('state=cancelled'));
        $this->assertSame(['بلا'], $this->names('state=unrecorded'));
        $this->getJson('/api/hr/separations?state=closed')
            ->assertJsonPath('data.0.open', null)
            ->assertJsonPath('data.1.open', ['tasks' => 2, 'approvals' => 1, 'documents' => 0, 'evaluations' => 0, 'custody' => null, 'to_settle' => 3])
            ->assertJsonPath('data.1.days_left', null);
        $this->getJson('/api/hr/separations?state=gone')->assertUnprocessable();

        // Filters, and what they do to every count.
        $this->assertSame(['أقدم'], $this->names('state=closed&reason=4'));
        $this->assertSame(['أقدم'], $this->names("state=closed&from={$this->day(-20)}&to={$this->day(-15)}"));
        $this->assertSame(['ثانٍ'], $this->names("department_id={$pending->department_id}"));
        $this->assertSame(['معتمد'], $this->names('state=approved&search='.urlencode('معتمد')));
        $this->assertSame(
            ['pending' => 0, 'approved' => 0, 'closed' => 1, 'rejected' => 0, 'cancelled' => 0, 'unrecorded' => 0],
            $this->getJson('/api/hr/separations?reason=4')->json('counts'),
        );
        $this->assertSame(1, $this->getJson("/api/hr/separations?to={$this->day(-300)}")->json('counts.unrecorded'));
        $this->assertSame(0, $this->getJson("/api/hr/separations?from={$this->day(-300)}")->json('counts.unrecorded'));

        // Another unit's holder.
        $this->hr([], ScopeType::Unit, $pending->department_id);
        $this->assertSame(['ثانٍ'], $this->names());
        $this->assertSame(
            ['pending' => 1, 'approved' => 0, 'closed' => 0, 'rejected' => 0, 'cancelled' => 0, 'unrecorded' => 0],
            $this->getJson('/api/hr/separations')->json('counts'),
        );
        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->getJson('/api/hr/separations')->assertForbidden();
    }

    public function test_ones_own_is_in_no_list(): void
    {
        $me = $this->actingAsAdmin();
        $me->forceFill(['employee_id' => $this->alone('أنا', ['status' => EmployeeStatus::Terminated])->id])->save();

        $this->assertSame([], $this->names('state=unrecorded'));
        $this->separationOf($me->refresh()->employee, $this->day(3));
        $response = $this->getJson('/api/hr/separations?state=approved');
        $this->assertSame([[], 0, 0], [$response->json('data'), $response->json('counts.approved'), $response->json('counts.unrecorded')]);
    }

    public function test_the_page_asks_a_fixed_number_of_queries(): void
    {
        $this->hr();
        $this->getJson('/api/hr/separations')->assertOk();   // the permission cache is warm from here
        $counts = [];
        foreach ([2, 10] as $more) {
            foreach (range(1, $more) as $n) {
                $employee = $this->leaver();
                $this->separationOf($employee, $this->day($n));
                $this->leaver(['status' => EmployeeStatus::Terminated]);
            }
            foreach (range(1, $more) as $n) {
                $this->returned($this->day(-90), $this->day(-$n));
            }
            foreach (['approved', 'closed', 'unrecorded'] as $state) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->getJson("/api/hr/separations?state={$state}")->assertOk()->assertJsonCount($more === 2 ? 2 : 12, 'data');
                $counts[$state][] = count(DB::getQueryLog());
            }
        }

        $this->assertSame($counts['approved'][0], $counts['approved'][1]);
        $this->assertSame($counts['closed'][0], $counts['closed'][1]);
        $this->assertSame($counts['unrecorded'][0], $counts['unrecorded'][1]);
    }

    public function test_who_has_come_back(): void
    {
        $this->returned($this->day(-90), $this->day(-60));
        $this->leftOn($this->leaver(), $this->day(-95));
        $this->hr();

        $this->assertSame([$this->day(-60), null], $this->getJson('/api/hr/separations?state=closed')->assertOk()->json('data.*.returned_on'));
    }

    public function test_the_contract_of_the_row(): void
    {
        $this->hr();
        $this->separationOf($employee = $this->leaver(), $this->day(5), ['reason' => SeparationReason::Transfer, 'company' => 'أصل']);
        $gone = $this->leaver(['status' => EmployeeStatus::Terminated, 'termination_date' => $this->day(-9)]);

        $row = $this->getJson('/api/hr/separations?state=approved')->json('data.0');
        $this->assertSame(['id', 'employee', 'state', 'reason', 'company', 'last_day', 'returned_on', 'days_left', 'open'], array_keys($row));
        $this->assertSame(['id', 'full_name', 'employee_number', 'department', 'job_title'], array_keys($row['employee']));
        $this->assertSame(['id' => $employee->department_id, 'name' => $employee->department->name], $row['employee']['department']);
        $this->assertSame([['value' => 2, 'label' => 'معتمد'], ['value' => 4, 'label' => 'نقل إلى شركة شقيقة'], 'أصل', $this->day(5), 5], [$row['state'], $row['reason'], $row['company'], $row['last_day'], $row['days_left']]);

        $row = $this->getJson('/api/hr/separations?state=unrecorded')->json('data.0');
        $this->assertSame(['id', 'employee', 'state', 'reason', 'company', 'last_day', 'returned_on', 'days_left', 'open'], array_keys($row));
        $this->assertSame([null, $gone->id, null, null, $this->day(-9), null], [$row['id'], $row['employee']['id'], $row['state'], $row['reason'], $row['last_day'], $row['open']]);
        $this->assertSame(SeparationReason::Resignation->describe(), $this->getJson('/api/hr/separations')->json('reasons.0'));
    }

    private function alone(string $first, array $with): Employee
    {
        $employee = $this->named($first, $with);
        $employee->user()->forceDelete();

        return $employee;
    }
}
