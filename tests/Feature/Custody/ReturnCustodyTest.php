<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemCondition;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\HR\Enums\EmployeeStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Taking items back (custody design §6, §8). */
class ReturnCustodyTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_taking_one_back(): void
    {
        $holder = $this->leaver();
        $handover = $this->signed($holder, item: $this->item(['name' => 'Dell 5420']));
        $by = $this->finance();

        $this->takeBack($handover, ['condition' => 3, 'defects' => 'خدش', 'note' => 'الشاحن ناقص'])->assertOk()
            ->assertJsonPath('data.status.label', 'أُعيدت')
            ->assertJsonPath('data.returned_on', $this->day())
            ->assertJsonPath('data.return_condition.label', 'فيه عيوب')
            ->assertJsonPath('data.return_defects', 'خدش')
            ->assertJsonPath('data.return_note', 'الشاحن ناقص');
        $this->assertSame($by->id, $handover->fresh()->returned_by);
        $this->assertSame(ItemState::Available, $handover->item->fresh()->state);
        $this->assertSame([['custody.returned', 'Dell 5420، الحالة: فيه عيوب.']], $this->custodyTold($holder->user));

        $this->postJson('/api/custody/handovers', ['employee_id' => $this->leaver()->id, 'handed_on' => $this->day(), 'items' => [['item_id' => $handover->item_id, 'condition' => 2]]])->assertCreated();

        $broken = $this->signed($this->leaver());
        $this->takeBack($broken, ['condition' => 4, 'defects' => 'لا يعمل', 'retire' => true])->assertOk();
        $this->assertSame([ItemState::Retired, 'أُعيد: تالف'], [$broken->item->fresh()->state, $broken->item->fresh()->retire_reason]);
    }

    public function test_whoever_holds_it_now(): void
    {
        $this->finance();
        $suspended = $this->leaver(['status' => EmployeeStatus::Suspended]);
        $gone = $this->leaver();
        $back = $this->returned($this->day(-60), $this->day(-10));
        $theirs = $this->signed($back, ['handed_on' => $this->day(-90)]);
        $still = $this->signed($gone, ['handed_on' => $this->day(-9)]);
        $this->leftOn($gone, $this->day(-2));

        Sanctum::actingAs($back->user);
        $this->getJson('/api/me/custody')->assertJsonPath('data.current.0.id', $theirs->id);

        $this->finance();
        foreach ([
            $this->handed($this->leaver()),
            $this->handed($this->leaver(), ['status' => HandoverStatus::Objected]),
            $this->signed($suspended),
            $still,
            $theirs,
        ] as $handover) {
            $this->takeBack($handover)->assertOk();
            $this->assertSame([HandoverStatus::Returned, ItemState::Available], [$handover->fresh()->status, $handover->item->fresh()->state]);
        }
    }

    public function test_the_day(): void
    {
        $this->finance();
        $handover = $this->signed($this->leaver(), ['handed_on' => $this->day(-5)]);

        $this->takeBack($handover, ['returned_on' => $this->day(-6)])->assertUnprocessable()->assertJsonValidationErrorFor('returned_on');
        $this->takeBack($handover, ['returned_on' => $this->day(1)])->assertUnprocessable()->assertJsonValidationErrorFor('returned_on');
        $this->takeBack($handover, ['returned_on' => null])->assertUnprocessable()->assertJsonValidationErrorFor('returned_on');
        $this->takeBack($handover, ['returned_on' => $this->day(-5)])->assertOk();
        $this->takeBack($this->signed($this->leaver(), ['handed_on' => null]), ['returned_on' => '2021-01-01'])->assertOk();
    }

    public function test_the_condition(): void
    {
        $this->finance();
        $handover = $this->signed($this->leaver());

        $this->takeBack($handover, ['condition' => 1])->assertUnprocessable()->assertJsonValidationErrorFor('condition');
        $this->takeBack($handover, ['condition' => 3])->assertUnprocessable()->assertJsonValidationErrorFor('defects');
        $this->takeBack($handover, ['condition' => 4, 'defects' => ' '])->assertUnprocessable()->assertJsonValidationErrorFor('defects');
        $this->assertSame(HandoverStatus::Signed, $handover->fresh()->status);
    }

    public function test_correcting_a_return(): void
    {
        $this->finance();
        $holder = $this->leaver();
        $handover = $this->signed($holder, item: $this->item(['name' => 'Dell 5420']));
        $url = "/api/custody/handovers/{$handover->id}/return";

        $this->patchJson($url, ['condition' => 2])->assertConflict()->assertJsonPath('message', 'لم تُسجَّل إعادة هذه العهدة.');
        $this->takeBack($handover)->assertOk();
        $this->forget();

        $this->patchJson($url, ['returned_on' => $this->day()])->assertUnprocessable()->assertJsonValidationErrorFor('returned_on');
        $this->patchJson($url, ['condition' => 4])->assertUnprocessable()->assertJsonValidationErrorFor('defects');
        $this->patchJson($url, ['condition' => 4, 'defects' => 'الشاشة مكسورة'])->assertOk()->assertJsonPath('data.return_condition.label', 'تالف');
        $this->assertSame([['custody.returned', 'صُحّحت حالة Dell 5420: تالف.']], $this->custodyTold($holder->user));
        $this->patchJson($url, ['note' => 'ملاحظة'])->assertOk()->assertJsonPath('data.return_defects', 'الشاشة مكسورة')->assertJsonPath('data.return_note', 'ملاحظة');
        $this->assertCount(1, $this->custodyTold($holder->user));   // a note is not theirs to know

        $mistake = $this->handed($this->leaver(), ['status' => HandoverStatus::Cancelled], $handover->item);
        $this->patchJson($url, ['condition' => 2])->assertOk();
        $mistake->delete();
        $this->handed($this->leaver(), item: $handover->item);
        $this->patchJson($url, ['condition' => 2])->assertConflict()->assertJsonPath('message', 'سُلّم الغرض من جديد، فلا تُعدَّل إعادته.');
    }

    public function test_not_ones_own(): void
    {
        foreach ([$this->finance(), $this->administrator()] as $user) {
            $open = $this->signed($user->employee);
            $returned = $this->signed($user->employee, ['status' => HandoverStatus::Returned, 'returned_on' => $this->day(), 'return_condition' => ItemCondition::Good]);
            Sanctum::actingAs($user);

            $this->takeBack($open)->assertForbidden()->assertJsonPath('message', 'عهدتك يسجّلها شخص آخر.');
            $this->patchJson("/api/custody/handovers/{$returned->id}/return", ['condition' => 2])->assertForbidden();
        }

        $this->viewer();
        $this->takeBack($this->signed($this->leaver()))->assertForbidden();
    }

    public function test_twice(): void
    {
        $this->finance();
        $handover = $this->signed($this->leaver());

        $this->takeBack($handover)->assertOk();
        $this->takeBack($handover)->assertConflict()->assertJsonPath('message', 'لم تعد هذه العهدة مفتوحة.');
    }

    public function test_who_holds_something_is_not_deleted(): void
    {
        $holder = $this->leaver();
        $handover = $this->signed($holder);
        $this->actingAsUserWithPermissions(['hr.employees.view', 'hr.employees.delete']);

        $this->deleteJson("/api/hr/employees/{$holder->id}")->assertConflict()->assertJsonPath('message', 'لديه عهدة لم تُعَد. سجّل إعادتها أولاً، ثم احذف السجل.');
        $this->assertNotSoftDeleted($holder);

        $handover->update(['status' => HandoverStatus::Returned]);
        $this->deleteJson("/api/hr/employees/{$holder->id}")->assertOk();
        $this->assertSoftDeleted($holder);
    }

    private function takeBack(CustodyHandover $handover, array $with = [])
    {
        return $this->postJson("/api/custody/handovers/{$handover->id}/return", ['returned_on' => $this->day(), 'condition' => 2, ...$with]);
    }
}
