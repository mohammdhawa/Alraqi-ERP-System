<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Before it is signed, Finance corrects a handover or cancels it (custody design §5.3; plan K2, K3). */
class CorrectHandoverTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_correcting(): void
    {
        $to = $this->leaver();
        $handover = $this->objected($to);
        $this->finance();

        $this->patchJson("/api/custody/handovers/{$handover->id}", ['condition' => 3, 'defects' => 'خدش', 'handed_on' => $this->day(-3)])
            ->assertOk()->assertJsonPath('data.status.label', 'بانتظار التوقيع')->assertJsonPath('data.defects', 'خدش');

        $handover->refresh();
        $this->assertSame([null, null, null, null], [$handover->objection, $handover->objected_at, $handover->reminded_3_at, $handover->reminded_7_at]);
        $this->assertTrue($handover->asked_at->isToday());
        $this->assertSame($this->day(-3), $handover->handed_on->toDateString());
        $this->assertSame([['custody.corrected', "{$handover->item->name}. راجعها ووقّع استلامها."]], $this->custodyTold($to->user));

        $this->patchJson("/api/custody/handovers/{$handover->id}", ['before_system' => true, 'extras' => 'حقيبة'])->assertOk()
            ->assertJsonPath('data.handed_on', null)->assertJsonPath('data.extras', 'حقيبة')->assertJsonPath('data.defects', 'خدش');
        $this->patchJson("/api/custody/handovers/{$handover->id}", ['condition' => 2])->assertOk()->assertJsonPath('data.defects', null);
    }

    public function test_what_a_correction_cannot_say(): void
    {
        $handover = $this->handed($this->leaver());
        $this->finance();
        $url = "/api/custody/handovers/{$handover->id}";

        $this->patchJson($url, ['condition' => 3])->assertUnprocessable()->assertJsonValidationErrorFor('defects');
        $this->patchJson($url, ['handed_on' => $this->day(1)])->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->patchJson($url, ['handed_on' => '2019-12-31'])->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->patchJson($url, ['handed_on' => $this->day(), 'before_system' => true])->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->assertSame($this->day(-1), $handover->fresh()->handed_on->toDateString());

        $this->incident($handover, ['happened_on' => $this->day(-1)]);
        $this->patchJson($url, ['handed_on' => $this->day()])->assertUnprocessable()
            ->assertJsonPath('errors.handed_on.0', "سُجّل تلفه في {$this->day(-1)}، فلا يكون التسليم بعده.");
        $this->patchJson($url, ['handed_on' => $this->day(-1)])->assertOk();
    }

    public function test_once_it_is_over_or_signed(): void
    {
        $signed = $this->signed($this->leaver());
        $returned = $this->handed($this->leaver(), ['status' => HandoverStatus::Returned, 'returned_on' => $this->day()]);
        $cancelled = $this->handed($this->leaver(), ['status' => HandoverStatus::Cancelled]);
        $this->finance();

        $this->patchJson("/api/custody/handovers/{$signed->id}", ['condition' => 1])->assertConflict()->assertJsonPath('message', 'وقّعها الموظف، فلا تُعدَّل.');
        $this->postJson("/api/custody/handovers/{$signed->id}/cancel", ['reason' => 'خطأ'])->assertConflict()->assertJsonPath('message', 'وقّعها الموظف، فلا تُلغى. سجّل إعادتها.');
        foreach ([$returned, $cancelled] as $over) {
            $this->patchJson("/api/custody/handovers/{$over->id}", ['condition' => 1])->assertConflict()->assertJsonPath('message', 'لم تعد هذه العهدة مفتوحة.');
            $this->postJson("/api/custody/handovers/{$over->id}/cancel", ['reason' => 'خطأ'])->assertConflict();
        }
    }

    /** What they refused to sign for may be the card itself: a wrong serial number. */
    public function test_correcting_the_card(): void
    {
        $to = $this->leaver();
        $handover = $this->objected($to);
        $this->finance();
        $card = "/api/custody/items/{$handover->item_id}";

        $this->patchJson($card, ['value' => 300, 'note' => 'ملاحظة', 'name' => $handover->item->name])->assertOk();
        $this->assertSame(HandoverStatus::Objected, $handover->fresh()->status);
        $this->assertSame([], $this->custodyTold($to->user));

        $this->patchJson($card, ['number' => '7XK12'])->assertOk();
        $this->assertSame(HandoverStatus::Awaiting, $handover->fresh()->status);
        $this->assertNull($handover->fresh()->objection);
        $this->assertSame('custody.corrected', $this->custodyTold($to->user)[0][0]);

        $signed = $this->signed($this->leaver());
        $before = $signed->getAttributes();
        $this->patchJson("/api/custody/items/{$signed->item_id}", ['number' => '9ZZ'])->assertOk();
        $this->assertSame($before, $signed->fresh()->getAttributes());
    }

    public function test_cancelling(): void
    {
        $by = $this->finance();
        $handover = $this->objected($this->leaver());
        $url = "/api/custody/handovers/{$handover->id}/cancel";

        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrorFor('reason');
        $this->postJson($url, ['reason' => 'أُدخلت خطأً'])->assertOk()->assertJsonPath('data.status.label', 'ملغاة');

        $handover->refresh();
        $this->assertSame([$by->id, 'أُدخلت خطأً'], [$handover->cancelled_by, $handover->cancel_reason]);
        $this->assertSame(ItemState::Available, $handover->item->state);
    }

    public function test_not_ones_own(): void
    {
        $me = $this->finance();
        $administrator = $this->administrator();

        foreach ([$me, $administrator] as $user) {
            $handover = $this->handed($user->employee);
            Sanctum::actingAs($user);
            $this->patchJson("/api/custody/handovers/{$handover->id}", ['condition' => 1])->assertForbidden()->assertJsonPath('message', 'عهدتك يسجّلها شخص آخر.');
            $this->postJson("/api/custody/handovers/{$handover->id}/cancel", ['reason' => 'خطأ'])->assertForbidden();
        }
    }

    private function objected($to)
    {
        return $this->handed($to, [
            'status'        => HandoverStatus::Objected,
            'objection'     => 'الرقم خطأ',
            'objected_at'   => now()->subDay(),
            'asked_at'      => now()->subDays(8),
            'reminded_3_at' => now()->subDays(5),
            'reminded_7_at' => now()->subDay(),
        ]);
    }
}
