<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The system never tells someone that they are leaving (end-of-service design §8, §9). */
class SeparationPrivacyTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private const READS_ALL = ['approvals.view', 'approvals.reassign', 'auth.audit.view', 'auth.audit.viewValues', 'hr.employees.viewSalary', 'hr.employees.update', 'attendance.records.view'];

    /** Recorded by a colleague and approved by المدير العام. */
    private function approvedByGm(Employee $employee): EmployeeSeparation
    {
        $gm = $this->gm();
        $this->hr();
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => SeparationReason::Dismissal->value, 'last_day' => $this->day(40), 'note' => 'سرّ'])->assertCreated();
        $step = ApprovalStep::query()->latest('id')->first();
        Sanctum::actingAs($gm);
        $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/approve")->assertOk();

        return $employee->separations()->sole();
    }

    private function assertTellsNothing(User $me): void
    {
        $approval = Approval::sole();
        $record = EmployeeSeparation::sole();
        Sanctum::actingAs($me);

        foreach (['/api/me/profile', "/api/hr/employees/{$me->employee_id}"] as $url) {
            $this->getJson($url)->assertOk()->assertJsonMissingPath('data.termination_date');
        }
        foreach (['/api/me/profile', "/api/hr/employees/{$me->employee_id}", '/api/hr/employees',
            '/api/approvals', '/api/auth/audit-logs?per_page=100', '/api/auth/notifications'] as $url) {
            $body = json_encode($this->getJson($url)->assertOk()->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach ([$this->day(40), SeparationReason::Dismissal->label(), 'سرّ', 'employee_separation'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, $url);
            }
        }

        $this->getJson("/api/approvals/{$approval->id}")->assertNotFound();
        $step = $approval->steps->first();
        $this->postJson("/api/approvals/{$approval->id}/steps/{$step->id}/approve")->assertNotFound();
        $this->patchJson("/api/approvals/{$approval->id}/steps/{$step->id}/assignee", ['employee_id' => $me->employee_id, 'reason' => 'أريد أن أعرف'])->assertNotFound();
        $this->getJson("/api/hr/separations/{$record->id}")->assertNotFound();
        $this->patchJson("/api/hr/separations/{$record->id}", ['leave_vacant' => true])->assertNotFound();
        $this->postJson("/api/hr/separations/{$record->id}/cancel", ['reason' => 'أريد أن أعرف'])->assertNotFound();
        $this->getJson("/api/hr/employees/{$me->employee_id}/separations")->assertNotFound();
        foreach (['approved', 'pending', 'closed'] as $state) {
            $page = $this->getJson("/api/hr/separations?state={$state}")->assertOk();
            $this->assertSame([[], 0], [$page->json('data'), array_sum($page->json('counts'))]);
        }

        foreach (self::rows($record, $approval) as $row) {
            $this->getJson("/api/auth/audit-logs/{$row}")->assertNotFound();
        }
    }

    /** @return list<int> the audit rows of the record, its approval and its step */
    private static function rows(EmployeeSeparation $record, Approval $approval): array
    {
        return DB::table('audit_logs')
            ->where(static fn ($any) => $any
                ->where(static fn ($one) => $one->where('auditable_type', 'employee_separation')->where('auditable_id', $record->id))
                ->orWhere(static fn ($one) => $one->where('auditable_type', 'approval')->where('auditable_id', $approval->id))
                ->orWhere(static fn ($one) => $one->where('auditable_type', 'approval_step')->whereIn('auditable_id', $approval->steps->modelKeys())))
            ->pluck('id')->all();
    }

    public function test_nothing_tells_the_person_themself(): void
    {
        $me = $this->hr(self::READS_ALL);   // works in HR, and reads everything company-wide
        $record = $this->approvedByGm($me->employee);

        $this->assertGreaterThanOrEqual(4, count(self::rows($record, Approval::sole())));
        $this->assertTellsNothing($me);
    }

    public function test_the_administrator_is_no_exception(): void
    {
        $me = $this->actingAsAdmin();
        $me->forceFill(['employee_id' => Employee::factory()->create()->id])->save();
        $this->approvedByGm($me->refresh()->employee);

        $this->assertTellsNothing($me);
    }

    public function test_others_still_read_it(): void
    {
        $record = $this->approvedByGm($this->leaver());
        $colleague = $this->hr(self::READS_ALL);
        $rows = self::rows($record, Approval::sole());

        $this->getJson("/api/hr/employees/{$record->employee_id}")->assertOk()->assertJsonPath('data.termination_date', $this->day(40));
        $listed = $this->getJson('/api/auth/audit-logs?per_page=100')->assertOk()->json('data.*.id');
        $this->assertSame([], array_diff($rows, $listed));
        $this->getJson("/api/auth/audit-logs/{$rows[0]}")->assertOk();

        // And theirs is still there when it is somebody else's that is hidden.
        $this->separationOf($colleague->employee, $this->day(5));
        $this->assertSame([], array_diff($rows, $this->getJson('/api/auth/audit-logs?per_page=100')->assertOk()->json('data.*.id')));
    }

    /** An empty calendar from some day on would say it as plainly as the date. */
    public function test_their_calendar_goes_on(): void
    {
        $this->at('2027-01-04 09:00');
        $this->seed(SchedulingSeeder::class);
        $me = $this->hr(self::READS_ALL);
        app(ScheduleAssigner::class)->assign($me->employee, WorkSchedule::query()->where('code', 'OFFICE')->sole(), '2027-01-04', null, $me);
        $span = 'from=2027-02-01&to=2027-02-28';
        $mine = "/api/me/attendance/days?{$span}";
        $grid = "/api/attendance/report/employee?employee_id={$me->employee_id}&{$span}";
        $shifts = fn (string $url): int => count(array_filter($this->getJson($url)->assertOk()->json('data.days.*.working_day')));

        $before = [$shifts($mine), $shifts($grid)];
        $this->assertGreaterThan(15, $before[0]);
        $this->separationOf($me->employee, '2027-01-31');

        $this->assertSame($before, [$shifts($mine), $shifts($grid)]);
        $this->hr(self::READS_ALL);
        $this->assertSame(0, $shifts($grid), 'for everyone else they have left');
    }

    /** The same answer with a record and without one. */
    public function test_deleting_ones_own_record_says_nothing_of_it(): void
    {
        foreach ([false, true] as $leaving) {
            $me = $this->hr(['hr.employees.delete']);
            if ($leaving) {
                $this->separationOf($me->employee, $this->day(9));
            }

            $this->deleteJson("/api/hr/employees/{$me->employee_id}")->assertForbidden()->assertJsonPath('message', 'لا يمكنك حذف سجلك.');
            $this->assertNotSoftDeleted($me->employee);
        }
    }

    /** `approvals.view` shows neither the reason nor why it was refused (design §9). */
    public function test_its_approval_in_the_audit_log_needs_the_permission(): void
    {
        $gm = $this->gm();
        $employee = $this->leaver();
        $this->hr();
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(40)])->assertCreated();
        $step = ApprovalStep::sole();
        Sanctum::actingAs($gm);
        $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/reject", ['note' => 'سرّ'])->assertOk();
        $rows = self::rows(EmployeeSeparation::sole(), Approval::sole());
        $leave = $this->undecidedLeave($this->leaver());
        $other = DB::table('audit_logs')->where('auditable_type', 'approval')->where('auditable_id', $leave->approval->id)->value('id');

        $this->actingAsUserWithPermissions(['auth.audit.view', 'auth.audit.viewValues', 'approvals.view']);
        foreach ($rows as $row) {
            $this->getJson("/api/auth/audit-logs/{$row}")->assertOk()->assertJsonMissingPath('data.new_values');
        }
        $this->getJson("/api/auth/audit-logs/{$other}")->assertOk()->assertJsonStructure(['data' => ['new_values']]);

        $this->actingAsUserWithPermissions(['auth.audit.view', 'auth.audit.viewValues', 'approvals.view', 'hr.separations.manage']);
        foreach ($rows as $row) {
            $this->getJson("/api/auth/audit-logs/{$row}")->assertOk()->assertJsonStructure(['data' => ['new_values']]);
        }
    }
}
