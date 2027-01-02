<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Approvals\Enums\SkipReason;
use App\Modules\Approvals\Enums\StepStatus;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Departments\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** No money is taken without المدير العام (custody design §7). */
class CustodyDeductionTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_approving(): void
    {
        $gm = $this->gm();
        $holder = $this->leaver();
        $incident = $this->lost($holder);
        $finance = $this->finance();

        $id = $this->propose($incident, '317.25')->assertCreated()->assertJsonPath('data.state.label', 'بانتظار المدير العام')->json('data.id');
        $this->assertSame([], $this->custodyTold($holder->user));
        $this->assertDatabaseHas('notifications', ['user_id' => $gm->id, 'type' => 'approval.step_pending', 'title' => 'حسم عهدة بانتظار قرارك']);

        Sanctum::actingAs($gm);
        $this->getJson('/api/me/approvals')->assertOk()
            ->assertJsonPath('data.0.subject.title', "حسم عهدة: {$holder->full_name}")
            ->assertJsonPath('data.0.subject.summary', "iPhone 13 · فُقدت {$this->day()} · القيمة 450$ · الحسم 317.25$ · في الطريق");
        $this->decide('approve')->assertOk();

        $deduction = CustodyDeduction::findOrFail($id);
        $this->assertSame(DeductionStatus::Approved, $deduction->status);
        $this->assertNotNull($deduction->approved_at);
        $this->assertSame([['custody.decided', "اعتُمد حسم 317.25$ على {$holder->full_name}."]], $this->custodyTold($finance));
        $this->assertSame([['custody.deduction', 'iPhone 13: 317.25$.']], $this->custodyTold($holder->user));
    }

    public function test_refusing(): void
    {
        $gm = $this->gm();
        $holder = $this->leaver();
        $incident = $this->lost($holder);
        $finance = $this->finance();
        $this->propose($incident, '450')->assertCreated();

        Sanctum::actingAs($gm);
        $this->decide('reject')->assertUnprocessable()->assertJsonValidationErrorFor('note');
        $this->decide('reject', ['note' => 'اقترحوا 200'])->assertOk();
        $this->assertSame(DeductionStatus::Rejected, CustodyDeduction::sole()->status);
        $this->assertSame([['custody.decided', "رُفض حسم 450$ على {$holder->full_name}: اقترحوا 200"]], $this->custodyTold($finance));
        $this->assertSame([], $this->custodyTold($holder->user));

        Sanctum::actingAs($finance);
        $this->getJson('/api/custody/deductions/'.CustodyDeduction::sole()->id)->assertOk()->assertJsonPath('data.refusal_note', 'اقترحوا 200');
        $this->propose($incident, '200')->assertCreated();
        $this->assertSame([DeductionStatus::Rejected, DeductionStatus::Waiting], $incident->deductions()->get()->pluck('status')->all());
    }

    public function test_what_is_refused(): void
    {
        $finance = $this->finance();
        $incident = $this->lost($this->leaver());

        $this->propose($incident, '100')->assertUnprocessable()->assertJsonPath('message', 'لا يوجد مدير عام في الهيكل التنظيمي، فلا يمكن إرسال الاقتراح.');
        $this->assertSame('undecided', $incident->fresh()->settlement());
        $this->assertSame(0, CustodyDeduction::count());

        $gm = $this->gm();
        $gm->update(['is_active' => false]);
        $this->propose($incident, '100')->assertUnprocessable();
        $this->assertSame(0, CustodyDeduction::count());
        $gm->update(['is_active' => true]);

        $this->propose($this->incident($this->handed($this->leaver())), '10')->assertUnprocessable()->assertJsonPath('message', 'لم يوقّع الموظف استلامها، فلا يُقترح حسم.');
        foreach (['0', '450.01', '1.005', null] as $amount) {
            $this->propose($incident, $amount)->assertUnprocessable()->assertJsonValidationErrorFor('amount');
        }
        $this->propose($this->lost($gm->employee), '10')->assertUnprocessable()->assertJsonPath('message', 'لا يُقترح حسم على المدير العام من هنا.');

        $this->propose($incident, '450')->assertCreated();
        $this->propose($incident, '10')->assertConflict()->assertJsonPath('message', 'لهذا الفقدان أو التلف حسم قائم.');

        $finance->update(['employee_id' => null]);
        Sanctum::actingAs($finance->refresh());
        $this->propose($this->lost($this->leaver()), '10')->assertUnprocessable()->assertJsonPath('message', 'حسابك غير مرتبط بموظف، فلا يمكنك اقتراح حسم.');
    }

    public function test_the_general_manager_records_it(): void
    {
        $gm = $this->finance(employee: $this->gm()->employee);
        $holder = $this->leaver();

        $this->propose($this->lost($holder), '100')->assertCreated()->assertJsonPath('data.state.label', 'معتمد');
        $this->assertSame(0, Approval::count());
        $this->assertCount(1, $this->custodyTold($holder->user));
        $this->assertSame([], $this->custodyTold($gm));
    }

    public function test_it_goes_to_nobody_else(): void
    {
        $gm = $this->gm();
        $this->finance();
        $id = $this->propose($this->lost($this->leaver()), '100')->json('data.id');
        $approval = Approval::sole();

        $this->actingAsAdmin();
        $this->patchJson("/api/approvals/{$approval->id}/steps/{$approval->steps->sole()->id}/assignee", ['employee_id' => $this->leaver()->id, 'reason' => 'غائب'])
            ->assertUnprocessable()->assertJsonPath('message', 'قرار الحسم للمدير العام وحده.');

        Department::query()->where('level', 1)->sole()->update(['manager_id' => $this->leaver()->id]);
        Sanctum::actingAs($gm);
        $this->decide('approve')->assertUnprocessable()->assertJsonPath('message', 'تغيّر المدير العام. يُلغى هذا الاقتراح ويُسجَّل من جديد.');

        $other = $this->finance();
        $this->postJson("/api/custody/deductions/{$id}/cancel", ['reason' => 'تغيّر المدير'])->assertOk()->assertJsonPath('data.state.label', 'ملغى')->assertJsonPath('data.cancel_reason', 'تغيّر المدير');
        $this->assertSame($other->id, CustodyDeduction::sole()->cancelled_by);
        $step = $approval->refresh()->steps()->sole();
        $this->assertSame([StepStatus::Skipped, SkipReason::ClosedByCancellation], [$step->status, $step->skip_reason]);
    }

    public function test_withdrawing(): void
    {
        $this->gm();
        $finance = $this->finance();
        $incident = $this->lost($this->leaver());
        $this->propose($incident, '100');

        $this->postJson('/api/approvals/'.Approval::sole()->id.'/withdraw')->assertOk();
        $deduction = CustodyDeduction::sole();
        $this->assertSame([DeductionStatus::Cancelled, null, $finance->id], [$deduction->status, $deduction->cancel_reason, $deduction->cancelled_by]);
        $this->propose($incident, '90')->assertCreated();
    }

    public function test_after_a_waiver(): void
    {
        $this->gm();
        $this->finance();
        $incident = $this->lost($this->leaver());
        $this->postJson("/api/custody/incidents/{$incident->id}/waive", ['reason' => 'قديم'])->assertOk();

        $this->propose($incident, '100')->assertCreated();
        $this->assertNull($incident->fresh()->no_deduction_reason);
        $this->assertSame('waiting', $incident->fresh()->settlement());
    }

    public function test_a_cancelled_deduction_cannot_be_approved(): void
    {
        $gm = $this->gm();
        $this->finance();
        $id = $this->propose($this->lost($this->leaver()), '100')->json('data.id');
        $this->postJson("/api/custody/deductions/{$id}/cancel", ['reason' => 'وُجد'])->assertOk();

        Sanctum::actingAs($gm);
        $this->decide('approve')->assertUnprocessable();
        $this->assertSame(DeductionStatus::Cancelled, CustodyDeduction::sole()->status);
    }

    public function test_cancelling_an_approved_one(): void
    {
        $gm = $this->gm();
        $holder = $this->leaver();
        $this->finance();
        $deduction = $this->deduction($this->lost($holder), DeductionStatus::Approved, ['amount' => '100']);
        $url = "/api/custody/deductions/{$deduction->id}/cancel";

        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrorFor('reason');
        $this->postJson($url, ['reason' => 'وُجد الهاتف'])->assertOk();
        $this->assertSame([['custody.deduction_cancelled', 'iPhone 13: 100$.']], $this->custodyTold($holder->user));
        $this->assertSame([['custody.deduction_cancelled', "{$holder->full_name}، iPhone 13: 100$. وُجد الهاتف"]], $this->custodyTold($gm));
        $this->postJson($url, ['reason' => 'مرة ثانية'])->assertConflict()->assertJsonPath('message', 'لا يمكن ذلك في حالة الحسم الحالية.');
    }

    public function test_taken(): void
    {
        $this->finance();
        $deduction = $this->deduction($this->lost($this->leaver()), DeductionStatus::Approved, ['approved_at' => now()->subDays(3)]);
        $url = "/api/custody/deductions/{$deduction->id}/taken";

        foreach ([null, $this->day(1), $this->day(-4)] as $day) {
            $this->postJson($url, ['taken_on' => $day])->assertUnprocessable()->assertJsonValidationErrorFor('taken_on');
        }
        $this->postJson($url, ['taken_on' => $this->day(-3)])->assertOk()->assertJsonPath('data.state.label', 'نُفّذ')->assertJsonPath('data.taken_on', $this->day(-3));
        $this->postJson("/api/custody/deductions/{$deduction->id}/cancel", ['reason' => 'وُجد'])->assertConflict();

        $waiting = $this->deduction($this->lost($this->leaver()), DeductionStatus::Waiting);
        $this->postJson("/api/custody/deductions/{$waiting->id}/taken", ['taken_on' => $this->day()])->assertConflict()->assertJsonPath('message', 'لا يمكن ذلك في حالة الحسم الحالية.');
    }

    public function test_after_a_signed_return(): void
    {
        $gm = $this->gm();
        $over = ['status' => HandoverStatus::Returned, 'returned_on' => $this->day()];
        $signed = $this->incident($this->signed($this->leaver(), $over));
        $unsigned = $this->incident($this->handed($this->leaver(), $over));
        $this->finance();

        $this->propose($unsigned, '10')->assertUnprocessable();
        $this->propose($signed, '10')->assertCreated();
        Sanctum::actingAs($gm);
        $this->decide('approve')->assertOk();
        $this->assertSame('approved', $signed->fresh()->settlement());
    }

    public function test_who_opens_one(): void
    {
        $unit = $this->unit('المشاريع');
        $gm = $this->gm();
        $holder = $this->leaver(['department_id' => $unit->id]);
        $this->finance();
        $id = $this->propose($this->lost($holder), '100')->json('data.id');
        $url = "/api/custody/deductions/{$id}";
        $this->getJson($url)->assertOk()->assertJsonPath('data.can', ['decide' => false, 'cancel' => true, 'take' => false]);

        Sanctum::actingAs($gm);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.can', ['decide' => true, 'cancel' => false, 'take' => false])
            ->assertJsonPath('data.employee.full_name', $holder->full_name)
            ->assertJsonPath('data.incident.details', 'في الطريق')
            ->assertJsonPath('data.signed.text.name', 'iPhone 13')
            ->assertJsonPath('data.approval_id', Approval::sole()->id);
        $this->decide('approve');
        $this->getJson($url)->assertOk()->assertJsonPath('data.can.decide', false);
        Department::query()->where('level', 1)->sole()->update(['manager_id' => $this->leaver()->id]);
        $this->getJson($url)->assertOk();

        $this->viewer(ScopeType::Unit, $unit->id);
        $this->getJson($url)->assertOk()->assertJsonPath('data.can', ['decide' => false, 'cancel' => false, 'take' => false]);
        $this->viewer(ScopeType::Unit, $this->unit('أخرى')->id);
        $this->getJson($url)->assertNotFound();
        $this->actingAsUserWithPermissions(['approvals.view']);
        $this->getJson($url)->assertNotFound();
        $this->getJson('/api/approvals')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_not_ones_own(): void
    {
        $this->gm();
        foreach ([$this->finance(), $this->administrator()] as $user) {
            $incident = $this->lost($user->employee);
            $approved = $this->deduction($this->lost($user->employee), DeductionStatus::Approved);
            Sanctum::actingAs($user);

            $this->propose($incident, '10')->assertForbidden()->assertJsonPath('message', 'عهدتك يسجّلها شخص آخر.');
            $this->postJson("/api/custody/deductions/{$approved->id}/cancel", ['reason' => 'لا'])->assertForbidden();
            $this->postJson("/api/custody/deductions/{$approved->id}/taken", ['taken_on' => $this->day()])->assertForbidden();
        }
    }

    private function lost($holder): CustodyIncident
    {
        $handover = $this->signed($holder, ['status' => HandoverStatus::Lost], $this->item(['name' => 'iPhone 13']));

        return $this->incident($handover, ['kind' => IncidentKind::Lost, 'details' => 'في الطريق', 'value' => '450.00']);
    }

    private function propose(CustodyIncident $incident, ?string $amount)
    {
        return $this->postJson("/api/custody/incidents/{$incident->id}/deductions", ['amount' => $amount]);
    }

    private function decide(string $how, array $with = [])
    {
        $approval = Approval::query()->latest('id')->first();

        return $this->postJson("/api/approvals/{$approval->id}/steps/{$approval->steps->sole()->id}/{$how}", $with);
    }
}
