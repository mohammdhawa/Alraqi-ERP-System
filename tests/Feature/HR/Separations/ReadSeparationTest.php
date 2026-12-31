<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** One record, and what the form needs before anything is sent (end-of-service design §9, §12, §13). */
class ReadSeparationTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    public function test_who_opens_a_record(): void
    {
        $gm = $this->gm();
        $employee = $this->leaver();
        $hr = $this->hr();
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(30), 'note' => 'سرّ'])->assertCreated();
        $record = EmployeeSeparation::sole();
        $url = "/api/hr/separations/{$record->id}";

        $this->getJson($url)->assertOk()->assertJsonPath('data.can', ['decide' => false, 'cancel' => true, 'change_unit' => false, 'correct' => false]);

        Sanctum::actingAs($gm);   // who holds no permission at all
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.note', 'سرّ')
            ->assertJsonPath('data.handover.to_settle', 0)
            ->assertJsonPath('data.approval_id', Approval::sole()->id)
            ->assertJsonPath('data.can', ['decide' => true, 'cancel' => false, 'change_unit' => false, 'correct' => false]);
        $step = ApprovalStep::sole();
        $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/reject", ['note' => 'يبقى'])->assertOk();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.can.decide', false)
            ->assertJsonPath('data.refusal_note', 'يبقى')
            ->assertJsonPath('data.decided_by.id', $gm->employee_id)
            ->assertJsonPath('data.recorded_by.id', $hr->employee_id)
            ->assertJsonPath('data.handover', null);

        $manager = $this->leaver();
        $employee->department->update(['manager_id' => $manager->id]);
        Sanctum::actingAs($manager->user);
        $this->getJson($url)->assertForbidden();
        $this->hr([], ScopeType::Unit, $manager->department_id);
        $this->getJson($url)->assertForbidden();
        $this->hr(employee: $employee);
        $this->getJson($url)->assertNotFound();
        $this->getJson("/api/hr/employees/{$employee->id}/separations")->assertNotFound();
        $this->patchJson($url, ['nothing' => 1])->assertNotFound();
        $this->postJson("{$url}/cancel")->assertNotFound();
    }

    public function test_the_contract_of_the_record(): void
    {
        [$unit, $employee, $next] = $this->managerLeaving($this->day(5));
        $record = $employee->separations()->sole();
        $hr = $this->hr();

        $data = $this->getJson("/api/hr/separations/{$record->id}")->assertOk()->json('data');
        $this->assertSame([
            'id', 'employee', 'state', 'reason', 'company', 'last_day', 'returned_on', 'days_left', 'open',
            'explanation', 'note', 'starts_on', 'unit', 'recorded_by', 'recorded_at', 'approval_id', 'decided_by', 'refusal_note',
            'approved_at', 'closed_at', 'cancelled_by', 'cancel_reason', 'handover', 'can',
        ], array_keys($data));
        $this->assertSame(
            ['id' => $unit->id, 'name' => $unit->name, 'next_manager' => ['id' => $next->id, 'full_name' => $next->full_name, 'employee_number' => $next->employee_number], 'leave_vacant' => false],
            $data['unit'],
        );
        $this->assertSame(['decide' => false, 'cancel' => true, 'change_unit' => true, 'correct' => false], $data['can']);
        $this->assertSame([null, null, null], [$data['recorded_by'], $data['approval_id'], $data['decided_by']]);
        $this->assertNotNull($data['approved_at']);

        $this->postJson("/api/hr/separations/{$record->id}/cancel", ['reason' => 'عاد عن قراره'])->assertOk();
        $data = $this->getJson("/api/hr/separations/{$record->id}")->json('data');
        $this->assertSame([$hr->employee_id, 'عاد عن قراره'], [$data['cancelled_by']['id'], $data['cancel_reason']]);
    }

    /** What was written at closing, not what is so today. */
    public function test_a_closed_record_shows_what_was_open_then(): void
    {
        $employee = $this->leaver();
        $record = $this->separationOf($employee, $this->day(-1));
        $this->undecidedLeave($this->leaver(), $employee);
        $this->artisan('hr:separations-close');
        ApprovalStep::sole()->update(['approver_id' => $this->leaver()->id]);   // reassigned since
        $this->hr();

        $this->getJson("/api/hr/separations/{$record->id}")->assertOk()
            ->assertJsonPath('data.handover.approvals', 1)
            ->assertJsonPath('data.open.approvals', 1)
            ->assertJsonPath('data.handover.unit', null)
            ->assertJsonPath('data.starts_on', '2020-01-01')
            ->assertJsonPath('data.can', ['decide' => false, 'cancel' => false, 'change_unit' => false, 'correct' => true]);
    }

    public function test_before_anything_is_sent(): void
    {
        $unit = $this->unit('إدارة المشاريع');
        $employee = $this->leaver(['department_id' => $unit->id]);
        $unit->update(['manager_id' => $employee->id]);
        $this->separationOf($employee, $this->day(5), ['status' => SeparationStatus::Rejected]);
        $this->hr();
        $url = "/api/hr/employees/{$employee->id}/separations";

        $data = $this->getJson("{$url}?last_day={$this->day(20)}")->assertOk()->json('data');
        $this->assertSame(['reasons', 'unit', 'handover', 'current', 'records', 'completes', 'return'], array_keys($data));
        $this->assertSame(array_map(static fn (SeparationReason $reason): array => $reason->describe(), SeparationReason::cases()), $data['reasons']);
        $this->assertSame(['id' => $unit->id, 'name' => 'إدارة المشاريع'], $data['unit']);
        $this->assertSame([0, []], [$data['handover']['to_settle'], $data['handover']['leave_after']]);
        $this->assertSame([null, 1, false], [$data['current'], count($data['records']), $data['completes']]);
        $this->getJson("{$url}?last_day=soon")->assertUnprocessable();

        $open = $this->separationOf($employee, $this->day(9), ['leave_vacant' => true, 'department_id' => $unit->id]);
        $data = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame([$open->id, 2, $open->id], [$data['current']['id'], count($data['records']), $data['records'][0]['id']]);

        $this->hr([], ScopeType::Unit, $this->leaver()->department_id);
        $this->getJson($url)->assertForbidden();
    }
}
