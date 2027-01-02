<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Handing items over (custody design §5.1, §10). */
class HandOverTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_an_item_is_with_one_person(): void
    {
        $item = $this->item(['name' => 'Dell 5420']);
        $first = $this->leaver();
        $this->finance();

        $this->hand($first, [['item_id' => $item->id, 'condition' => 2]])->assertCreated();
        $this->assertSame(ItemState::WithEmployee, $item->fresh()->state);

        $this->hand($this->leaver(), [['item_id' => $item->id, 'condition' => 2]])
            ->assertConflict()->assertJsonPath('message', "«Dell 5420» مع {$first->full_name}. سجّل إعادته أولاً.");
        $this->assertSame(1, CustodyHandover::count());
    }

    public function test_what_is_recorded(): void
    {
        $by = $this->finance();
        $to = $this->leaver();

        $this->hand($to, [['item_id' => $this->item(['name' => 'Dell 5420'])->id, 'condition' => 3, 'defects' => 'خدش', 'extras' => 'الشاحن']])
            ->assertCreated()
            ->assertJsonPath('data.0.item.name', 'Dell 5420')
            ->assertJsonPath('data.0.status.label', 'بانتظار التوقيع')
            ->assertJsonPath('data.0.condition.label', 'فيه عيوب')
            ->assertJsonPath('data.0.defects', 'خدش')
            ->assertJsonPath('data.0.extras', 'الشاحن')
            ->assertJsonPath('data.0.handed_on', $this->day(-1));

        $handover = CustodyHandover::sole();
        $this->assertSame([$by->id, $to->id], [$handover->recorded_by, $handover->employee_id]);
        $this->assertNotNull($handover->asked_at);
        $this->assertSame([['custody.handed', 'Dell 5420. راجعها ووقّع استلامها.']], $this->custodyTold($to->user));
        $this->assertDatabaseHas('notifications', ['user_id' => $to->user->id, 'title' => 'عهدة بانتظار توقيعك', 'reference_type' => 'custody_handover', 'reference_id' => $handover->id]);
    }

    public function test_several_at_once(): void
    {
        $this->finance();
        $to = $this->leaver();
        $a = $this->item();
        $b = $this->item();

        $this->hand($to, [
            ['item_id' => $b->id, 'condition' => 2],
            ['item_id' => $a->id, 'condition' => 1],
            ['item' => ['type' => 3, 'name' => 'خط MTN', 'number' => '0944 111', 'value' => 10], 'condition' => 1],
        ])->assertCreated()->assertJsonCount(3, 'data');
        $card = CustodyItem::query()->where('number', '0944111')->sole();
        $this->assertSame(ItemState::WithEmployee, $card->state);
        $this->assertSame([['custody.handed', '3 أغراض. راجعها ووقّع استلامها.']], $this->custodyTold($to->user));

        // One that is taken stops them all.
        $this->forget();
        $other = $this->leaver();
        $this->hand($other, [
            ['item' => ['type' => 1, 'name' => 'HP 840'], 'condition' => 1],
            ['item_id' => $a->id, 'condition' => 1],
        ])->assertConflict();
        $this->assertSame(0, $other->hasMany(CustodyHandover::class)->count());
        $this->assertFalse(CustodyItem::query()->where('name', 'HP 840')->exists());
        $this->assertSame([], $this->custodyTold($other->user));

        $twice = $this->item();
        $this->hand($other, [['item_id' => $twice->id, 'condition' => 1], ['item_id' => $twice->id, 'condition' => 1]])->assertUnprocessable();
        $this->hand($other, [['item_id' => $twice->id, 'item' => ['type' => 1, 'name' => 'HP'], 'condition' => 1]])->assertUnprocessable();
        $this->hand($other, [['condition' => 1]])->assertUnprocessable();
        $this->hand($other, [['item' => ['name' => 'HP'], 'condition' => 1]])->assertUnprocessable()->assertJsonValidationErrorFor('items.0.item.type');
        $this->hand($other, [])->assertUnprocessable()->assertJsonValidationErrorFor('items');
    }

    public function test_to_whom(): void
    {
        $me = $this->finance();
        $line = [['item_id' => $this->item()->id, 'condition' => 1]];

        foreach ([EmployeeStatus::Suspended, EmployeeStatus::Terminated] as $status) {
            $this->hand($this->leaver(['status' => $status]), $line)->assertUnprocessable()->assertJsonPath('message', 'هذا الموظف ليس على رأس عمله.');
        }
        $deleted = $this->leaver();
        $deleted->delete();
        $this->hand($deleted, $line)->assertUnprocessable()->assertJsonValidationErrorFor('employee_id');
        $this->hand($me->employee, $line)->assertForbidden()->assertJsonPath('message', 'عهدتك يسجّلها شخص آخر.');

        $administrator = $this->administrator();
        $this->hand($administrator->employee, $line)->assertForbidden();
        $this->assertSame(0, CustodyHandover::count());

        $this->viewer();
        $this->hand($this->leaver(), $line)->assertForbidden();
    }

    public function test_the_day(): void
    {
        $this->finance();
        $to = $this->leaver(['hire_date' => $this->day(-100)]);
        $item = $this->item();
        $line = [['item_id' => $item->id, 'condition' => 1]];

        $this->hand($to, $line, $this->day(1))->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->hand($to, $line, $this->day(-101))->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->hand($to, $line, null)->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->hand($to, $line, $this->day(), ['before_system' => true])->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');

        $this->hand($to, $line, null, ['before_system' => true])->assertCreated()->assertJsonPath('data.0.handed_on', null);
        $this->assertNull(CustodyHandover::sole()->handed_on);
    }

    public function test_not_before_it_came_back(): void
    {
        $this->finance();
        $item = $this->item();
        $this->handed($this->leaver(), ['status' => HandoverStatus::Returned, 'returned_on' => $this->day(-5)], $item);
        $line = [['item_id' => $item->id, 'condition' => 1]];

        $this->hand($this->leaver(), $line, $this->day(-6))->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->hand($this->leaver(), $line, null, ['before_system' => true])->assertUnprocessable()->assertJsonValidationErrorFor('handed_on');
        $this->hand($this->leaver(), $line, $this->day(-5))->assertCreated();
    }

    /** They came back to work and still have what they were given the first time. */
    public function test_from_an_earlier_period_of_work(): void
    {
        $this->finance();
        $back = $this->returned($this->day(-60), $this->day(-10));

        $this->hand($back, [['item_id' => $this->item()->id, 'condition' => 2]], $this->day(-90))->assertCreated();
    }

    public function test_the_condition(): void
    {
        $this->finance();
        $to = $this->leaver();
        $id = $this->item()->id;

        $this->hand($to, [['item_id' => $id, 'condition' => 3]])->assertUnprocessable()->assertJsonValidationErrorFor('items.0.defects');
        $this->hand($to, [['item_id' => $id, 'condition' => 4, 'defects' => 'مكسور']])->assertUnprocessable()->assertJsonValidationErrorFor('items.0.condition');
        $this->hand($to, [['item_id' => $id]])->assertUnprocessable()->assertJsonValidationErrorFor('items.0.condition');
        $this->hand($to, [['item_id' => $id, 'condition' => 2, 'defects' => 'لا شيء']])->assertCreated()->assertJsonPath('data.0.defects', null);

        foreach ([ItemState::Lost, ItemState::Retired] as $state) {
            $gone = $this->item(['name' => 'Kia Rio', 'state' => $state]);
            $this->hand($to, [['item_id' => $gone->id, 'condition' => 1]])->assertConflict()->assertJsonPath('message', '«Kia Rio» غير متاح.');
        }
    }

    public function test_choosing_someone(): void
    {
        $unit = $this->unit('المشاريع');
        $ahmad = $this->leaver(['first_name' => 'أحمد', 'last_name' => 'الحمصي', 'department_id' => $unit->id, 'employee_number' => '777001']);
        $this->leaver(['first_name' => 'أحمد', 'last_name' => 'الحموي', 'status' => EmployeeStatus::Suspended]);
        $me = $this->finance(employee: $this->leaver(['first_name' => 'أحمد', 'last_name' => 'المالي']));

        $this->getJson('/api/custody/people?search='.urlencode('أحمد حمصي'))->assertOk()
            ->assertExactJsonStructure(['success', 'message', 'data' => [['id', 'full_name', 'employee_number', 'department']], 'meta'])
            ->assertJsonPath('data.0.id', $ahmad->id)
            ->assertJsonPath('data.0.department', ['id' => $unit->id, 'name' => 'المشاريع']);
        $this->assertSame([$ahmad->id], array_column($this->getJson('/api/custody/people?search=777001')->json('data'), 'id'));
        $found = array_column($this->getJson('/api/custody/people?search='.urlencode('أحمد'))->json('data'), 'id');
        $this->assertSame([$ahmad->id], $found);
        $this->assertNotContains($me->employee_id, array_column($this->getJson('/api/custody/people')->json('data'), 'id'));

        $this->getJson('/api/custody/people?search[]=x')->assertUnprocessable()->assertJsonValidationErrorFor('search');

        $this->viewer();
        $this->getJson('/api/custody/people')->assertForbidden();
    }

    private function hand(Employee $to, array $items, string|false|null $day = false, array $extra = [])
    {
        return $this->postJson('/api/custody/handovers', [
            'employee_id' => $to->id,
            'handed_on'   => $day === false ? $this->day(-1) : $day,
            'items'       => $items,
            ...$extra,
        ]);
    }
}
