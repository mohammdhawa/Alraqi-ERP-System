<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** What was lost or damaged, and «بلا حسم» (custody design §7). */
class CustodyIncidentTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_a_loss(): void
    {
        $holder = $this->leaver();
        $handover = $this->signed($holder, item: $this->item(['name' => 'iPhone 13']));
        $by = $this->finance();

        $this->report($handover, ['kind' => 1, 'details' => 'في الطريق', 'value' => '450'])->assertCreated()
            ->assertJsonPath('data.kind.label', 'فُقدت')
            ->assertJsonPath('data.value', '450.00')
            ->assertJsonPath('data.settlement', 'undecided');
        $this->assertSame($by->id, CustodyIncident::sole()->recorded_by);
        $this->assertSame([HandoverStatus::Lost, ItemState::Lost], [$handover->fresh()->status, $handover->item->fresh()->state]);
        $this->assertSame([['custody.reported', "iPhone 13، {$this->day()}."]], $this->custodyTold($holder->user));
        $this->assertDatabaseHas('notifications', ['user_id' => $holder->user->id, 'title' => 'فُقدت عهدة']);

        $this->postJson("/api/custody/items/{$handover->item_id}/restore")->assertOk()->assertJsonPath('data.state.label', 'متاح');
        $this->assertSame(1, CustodyIncident::count());
        $this->postJson('/api/custody/handovers', ['employee_id' => $this->leaver()->id, 'handed_on' => $this->day(-1), 'items' => [['item_id' => $handover->item_id, 'condition' => 2]]])
            ->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
    }

    public function test_damage(): void
    {
        $this->finance();
        $holder = $this->leaver();
        $handover = $this->signed($holder);

        $this->report($handover)->assertCreated();
        $this->report($handover)->assertCreated();
        $this->assertSame([HandoverStatus::Signed, ItemState::WithEmployee], [$handover->fresh()->status, $handover->item->fresh()->state]);
        $this->assertSame(2, $handover->incidents()->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $holder->user->id, 'title' => 'تلف في عهدة']);

        $returned = $this->signed($this->leaver(), ['status' => HandoverStatus::Returned, 'returned_on' => $this->day()]);
        $this->report($returned)->assertCreated();
        $this->assertSame([HandoverStatus::Returned, ItemState::Available], [$returned->fresh()->status, $returned->item->fresh()->state]);
    }

    public function test_what_is_refused(): void
    {
        $this->finance();
        $handover = $this->signed($this->leaver());

        foreach (['details' => [null, '', str_repeat('ا', 1001)], 'value' => [null, 0, '1.005'], 'kind' => [null, 3], 'happened_on' => [null, $this->day(1), $this->day(-2)]] as $field => $values) {
            foreach ($values as $value) {
                $this->report($handover, [$field => $value])->assertUnprocessable()->assertJsonValidationErrorFor($field);
            }
        }
        $over = fn (HandoverStatus $status): CustodyHandover => $this->signed($this->leaver(), ['status' => $status]);
        $this->report($over(HandoverStatus::Returned), ['kind' => 1])->assertConflict()->assertJsonPath('message', 'لم تعد هذه العهدة مفتوحة.');
        $this->report($over(HandoverStatus::Lost), ['kind' => 1])->assertConflict();
        $this->report($over(HandoverStatus::Lost), ['kind' => 2])->assertConflict();
        $this->report($over(HandoverStatus::Cancelled), ['kind' => 2])->assertConflict();
        $this->assertSame(0, CustodyIncident::count());
    }

    public function test_waiving(): void
    {
        $gm = $this->gm();
        $holder = $this->leaver();
        $incident = $this->incident($this->signed($holder, item: $this->item(['name' => 'iPhone 13'])), ['value' => '450.50']);
        $this->finance();
        $url = "/api/custody/incidents/{$incident->id}/waive";

        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrorFor('reason');
        $this->postJson($url, ['reason' => 'سرقة موثّقة'])->assertOk()->assertJsonPath('data.settlement', 'waived')->assertJsonPath('data.no_deduction_reason', 'سرقة موثّقة');
        $this->assertSame([['custody.waived', "{$holder->full_name}: iPhone 13، القيمة 450.50$. سرقة موثّقة"]], $this->custodyTold($gm));
        $this->assertSame([], $this->custodyTold($holder->user));
        $this->postJson($url, ['reason' => 'مرة ثانية'])->assertConflict()->assertJsonPath('message', 'سُجّل بلا حسم من قبل.');

        $settled = $this->incident($this->signed($this->leaver()));
        $this->deduction($settled, DeductionStatus::Waiting);
        $this->postJson("/api/custody/incidents/{$settled->id}/waive", ['reason' => 'لا'])->assertConflict()->assertJsonPath('message', 'لهذا الفقدان أو التلف حسم قائم.');
    }

    /** What happened to المدير العام's own, and what they waived themself, is not news to them. */
    public function test_the_general_manager_is_not_told_of_their_own(): void
    {
        $gm = $this->gm();
        $theirs = $this->incident($this->signed($gm->employee));
        $this->finance();
        $this->postJson("/api/custody/incidents/{$theirs->id}/waive", ['reason' => 'قديم'])->assertOk();

        $gm = $this->finance(employee: $gm->employee);
        $another = $this->incident($this->signed($this->leaver()));
        $this->postJson("/api/custody/incidents/{$another->id}/waive", ['reason' => 'قديم'])->assertOk();
        $this->assertSame([], $this->custodyTold($gm));
    }

    public function test_correcting(): void
    {
        $this->finance();
        $incident = $this->incident($this->signed($this->leaver()), ['kind' => IncidentKind::Damaged]);
        $url = "/api/custody/incidents/{$incident->id}";

        $this->patchJson($url, ['value' => '80', 'details' => 'خدش في الشاشة', 'happened_on' => $this->day(-1)])->assertOk()
            ->assertJsonPath('data.value', '80.00')->assertJsonPath('data.details', 'خدش في الشاشة')->assertJsonPath('data.happened_on', $this->day(-1));
        $this->patchJson($url, ['kind' => 1])->assertUnprocessable()->assertJsonValidationErrorFor('kind');
        $this->patchJson($url, ['happened_on' => $this->day(-2)])->assertUnprocessable()->assertJsonValidationErrorFor('happened_on');

        $refused = $this->deduction($incident, DeductionStatus::Rejected);
        $this->patchJson($url, ['value' => '90'])->assertOk();
        $refused->update(['status' => DeductionStatus::Approved]);
        $this->patchJson($url, ['value' => '95'])->assertConflict()->assertJsonPath('message', 'لهذا الفقدان أو التلف حسم، فلا يُعدَّل.');
    }

    /** Being told is the only check المدير العام has on «بلا حسم», so the figure they were told stays true. */
    public function test_correcting_the_value_after_a_waiver(): void
    {
        $gm = $this->gm();
        $holder = $this->leaver();
        $incident = $this->incident($this->signed($holder, item: $this->item(['name' => 'iPhone 13'])), ['value' => '10', 'no_deduction_reason' => 'بسيط']);
        $this->finance();
        $url = "/api/custody/incidents/{$incident->id}";

        $this->patchJson($url, ['details' => 'خدش', 'value' => 10])->assertOk();
        $this->assertSame([], $this->custodyTold($gm));
        $this->patchJson($url, ['value' => 5000])->assertOk()->assertJsonPath('data.settlement', 'waived');
        $this->assertSame([['custody.waived', "{$holder->full_name}: iPhone 13، القيمة 5000$. بسيط"]], $this->custodyTold($gm));
    }

    public function test_not_ones_own(): void
    {
        foreach ([$this->finance(), $this->administrator()] as $user) {
            $handover = $this->signed($user->employee);
            $incident = $this->incident($handover);
            Sanctum::actingAs($user);

            $this->report($handover)->assertForbidden()->assertJsonPath('message', 'عهدتك يسجّلها شخص آخر.');
            $this->patchJson("/api/custody/incidents/{$incident->id}", ['value' => 1])->assertForbidden();
            $this->postJson("/api/custody/incidents/{$incident->id}/waive", ['reason' => 'لا'])->assertForbidden();
        }

        $this->viewer();
        $this->report($this->signed($this->leaver()))->assertForbidden();
    }

    private function report(CustodyHandover $handover, array $with = [])
    {
        return $this->postJson("/api/custody/handovers/{$handover->id}/incidents", [
            'kind' => 2, 'happened_on' => $this->day(), 'details' => 'سقط من الطاولة', 'value' => 100, ...$with,
        ]);
    }
}
