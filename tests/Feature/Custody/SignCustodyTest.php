<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemCondition;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Documents\Models\EmployeeSignature;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The employee signs for what they were handed, or says it is not so (custody design §5.2). */
class SignCustodyTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_what_was_signed_stays_as_it_read(): void
    {
        $me = $this->leaver();
        $this->drawnSignature($me);
        $handover = $this->handed($me, ['condition' => ItemCondition::Good], $this->item(['name' => 'Dell 5420', 'number' => '7XK12']));

        $this->sign($me->user, [$handover])->assertOk();

        $handover->refresh();
        $this->assertSame(HandoverStatus::Signed, $handover->status);
        $this->assertSame(EmployeeSignature::sole()->id, $handover->signature_id);
        $this->assertSame(1, $handover->confirmed_by->value);
        // Not in any order: MySQL 8 keeps JSON keys in its own.
        $this->assertEquals([
            'statement' => 'استلمت ما يلي، وهو في عهدتي حتى أعيده.', 'type' => 'حاسوب', 'name' => 'Dell 5420', 'number' => '7XK12',
            'condition' => 'جيد', 'defects' => null, 'extras' => null, 'handed_on' => $this->day(-1),
        ], $handover->signed_text);

        $handover->item->update(['name' => 'Dell 7490', 'number' => '9ZZ']);
        $this->getJson('/api/me/custody')->assertJsonPath('data.current.0.name', 'Dell 5420')->assertJsonPath('data.current.0.number', '7XK12');
    }

    public function test_nobody_signs_what_they_did_not_see(): void
    {
        $me = $this->leaver();
        $this->drawnSignature($me);
        [$a, $b, $c] = [$this->handed($me), $this->handed($me), $this->handed($me)];
        $versions = $this->versions($me->user);

        $a->askAgain(['extras' => 'الشاحن']);
        $this->send($me->user, [$a->id => $versions[$a->id], $b->id => $versions[$b->id]])
            ->assertConflict()->assertJsonPath('message', 'تغيّرت التفاصيل. راجعها ثم وقّع.');
        $b->item->update(['number' => '9ZZ']);
        $this->send($me->user, [$b->id => $versions[$b->id]])->assertConflict();

        $c->update(['status' => HandoverStatus::Cancelled]);
        $this->send($me->user, [$c->id => $versions[$c->id]])->assertConflict()->assertJsonPath('message', 'لم تعد هذه العهدة بانتظار توقيعك.');
        $this->assertSame(0, CustodyHandover::query()->whereNotNull('signed_at')->count());

        $this->sign($me->user, [$a, $b])->assertOk();
        $this->assertSame(2, CustodyHandover::query()->where('status', HandoverStatus::Signed)->count());
    }

    public function test_confirming_first(): void
    {
        $me = $this->leaver();
        $me->user->update(['password' => Hash::make('صحيحة')]);
        $handover = $this->handed($me);

        $this->sign($me->user, [$handover], [])->assertUnprocessable()->assertJsonValidationErrorFor('confirmed_by');
        $this->sign($me->user, [$handover], ['confirmed_by' => 2])->assertUnprocessable()->assertJsonValidationErrorFor('password');
        $this->sign($me->user, [$handover], ['confirmed_by' => 2, 'password' => 'خطأ'])->assertUnprocessable()->assertJsonPath('message', 'كلمة المرور غير صحيحة.');
        $this->sign($me->user, [$handover], ['confirmed_by' => 2, 'password' => 'صحيحة'])->assertStatus(428);
        $this->assertSame(HandoverStatus::Awaiting, $handover->fresh()->status);

        $this->drawnSignature($me);
        $this->sign($me->user, [$handover], ['confirmed_by' => 2, 'password' => 'صحيحة'])->assertOk();
        $this->assertSame(2, $handover->fresh()->confirmed_by->value);
    }

    public function test_only_ones_own(): void
    {
        $me = $this->leaver();
        $this->drawnSignature($me);
        $mine = $this->handed($me);
        $theirs = $this->handed($this->leaver());
        $version = $this->versions($theirs->employee->user)[$theirs->id];

        $this->send($me->user, [$mine->id => $this->versions($me->user)[$mine->id], $theirs->id => $version])->assertNotFound();
        $this->postJson("/api/me/custody/{$theirs->id}/object", ['reason' => 'لا'])->assertNotFound();
        $this->assertSame([HandoverStatus::Awaiting, HandoverStatus::Awaiting], [$mine->fresh()->status, $theirs->fresh()->status]);

        $administrator = $this->administrator();
        $this->send($administrator, [$theirs->id => $version])->assertNotFound();
        $this->postJson("/api/me/custody/{$theirs->id}/object", ['reason' => 'لا'])->assertNotFound();

        Sanctum::actingAs(User::factory()->create(['employee_id' => null]));
        $this->getJson('/api/me/custody')->assertForbidden();
        $this->postJson("/api/me/custody/{$theirs->id}/object", ['reason' => 'لا'])->assertForbidden();
    }

    public function test_objecting(): void
    {
        $colleague = $this->finance();
        $me = $this->finance();   // who holds the permission too
        $handover = $this->handed($me->employee, item: $this->item(['name' => 'Dell 5420']));
        $this->drawnSignature($me->employee);
        $url = "/api/me/custody/{$handover->id}/object";

        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrorFor('reason');
        $this->postJson($url, ['reason' => str_repeat('ا', 501)])->assertUnprocessable();
        $this->postJson($url, ['reason' => 'لم أستلمها'])->assertOk();

        $handover->refresh();
        $this->assertSame([HandoverStatus::Objected, 'لم أستلمها'], [$handover->status, $handover->objection]);
        $this->assertNotNull($handover->objected_at);
        $this->assertSame(ItemState::WithEmployee, $handover->item->state);
        $this->assertSame([['custody.objected', "{$me->employee->full_name}: Dell 5420. لم أستلمها"]], $this->custodyTold($colleague));
        $this->assertSame([], $this->custodyTold($me));

        $this->postJson($url, ['reason' => 'مرة ثانية'])->assertConflict()->assertJsonPath('message', 'اعترضت على هذه العهدة. تُصحَّح ثم توقّعها.');
        $this->sign($me, [$handover])->assertConflict()->assertJsonPath('message', 'اعترضت على هذه العهدة. تُصحَّح ثم توقّعها.');

        $signed = $this->signed($me->employee);
        $this->postJson("/api/me/custody/{$signed->id}/object", ['reason' => 'لا'])->assertConflict()->assertJsonPath('message', 'لم تعد هذه العهدة بانتظار توقيعك.');
    }

    /** As the app does: read the page, then sign what is on it. */
    private function sign(User $user, array $handovers, array $confirmation = ['confirmed_by' => 1])
    {
        $versions = $this->versions($user);

        return $this->send($user, collect($handovers)->mapWithKeys(static fn (CustodyHandover $one): array => [$one->id => $versions[$one->id] ?? 'x'])->all(), $confirmation);
    }

    /** @return array<int, string> */
    private function versions(User $user): array
    {
        Sanctum::actingAs($user);

        return array_column($this->getJson('/api/me/custody')->assertOk()->json('data.waiting'), 'version', 'id');
    }

    private function send(User $user, array $versions, array $confirmation = ['confirmed_by' => 1])
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/me/custody/sign', [
            'items' => collect($versions)->map(static fn (string $version, int $id): array => ['id' => $id, 'version' => $version])->values()->all(),
            ...$confirmation,
        ]);
    }
}
