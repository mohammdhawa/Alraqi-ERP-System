<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\HR\Models\Employee;
use App\Shared\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The cards (custody design §4). */
class CustodyItemsTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_adding_one(): void
    {
        $user = $this->finance();

        $this->postJson('/api/custody/items', ['type' => 1, 'name' => ' Dell 5420 ', 'number' => '7xk 12', 'value' => 450, 'note' => 'من المستودع'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Dell 5420')
            ->assertJsonPath('data.type', ['value' => 1, 'label' => 'حاسوب'])
            ->assertJsonPath('data.number', '7XK12')
            ->assertJsonPath('data.value', '450.00')
            ->assertJsonPath('data.state.label', 'متاح');
        $this->assertSame($user->id, CustodyItem::sole()->created_by);

        $refusals = [
            'type'   => [null, 9],
            'name'   => [null, '', str_repeat('ا', 151)],
            'value'  => [0, -3, '4.505', 'كثير'],
            'number' => [str_repeat('7', 101)],
            'note'   => [str_repeat('ا', 1001)],
        ];
        foreach ($refusals as $field => $values) {
            foreach ($values as $value) {
                $this->postJson('/api/custody/items', ['type' => 1, 'name' => 'Dell', $field => $value])->assertUnprocessable()->assertJsonValidationErrorFor($field);
            }
        }
        $this->assertSame(1, CustodyItem::count());
    }

    public function test_one_number_one_item(): void
    {
        $this->finance();
        $add = fn (int $type, string $name, ?string $number) => $this->postJson('/api/custody/items', ['type' => $type, 'name' => $name, 'number' => $number]);

        $add(1, 'Dell 5420', '7XK12')->assertCreated();
        $add(1, 'HP 840', ' 7xk 12 ')->assertConflict()->assertJsonPath('message', 'هذا الرقم مسجّل لـ«Dell 5420».');
        $add(2, 'iPhone 13', '7XK12')->assertCreated();
        $add(1, 'بلا رقم', null)->assertCreated();
        $other = $add(1, 'بلا رقم', '  ')->assertCreated()->assertJsonPath('data.number', null)->json('data.id');

        $this->patchJson("/api/custody/items/{$other}", ['number' => '7xk12'])->assertConflict();
        $this->patchJson("/api/custody/items/{$other}", ['name' => 'HP 840', 'value' => null])->assertOk()->assertJsonPath('data.name', 'HP 840');
        $mine = CustodyItem::query()->where('name', 'Dell 5420')->sole();
        $this->patchJson("/api/custody/items/{$mine->id}", ['type' => 2])->assertConflict();
        $this->patchJson("/api/custody/items/{$mine->id}", ['type' => 2, 'number' => null])->assertOk();
        $this->patchJson("/api/custody/items/{$mine->id}", ['type' => 1, 'number' => '7XK12'])->assertOk();
        $this->patchJson("/api/custody/items/{$mine->id}", ['number' => '7XK 12', 'value' => '300'])->assertOk()->assertJsonPath('data.value', '300.00');
    }

    public function test_retiring_and_bringing_back(): void
    {
        $this->finance();
        $item = $this->item(['name' => 'Kia Rio']);
        $url = "/api/custody/items/{$item->id}";

        $this->postJson("{$url}/restore")->assertConflict()->assertJsonPath('message', 'هذا الغرض ليس مفقوداً ولا خارج الاستعمال.');
        $this->postJson("{$url}/retire", [])->assertUnprocessable()->assertJsonValidationErrorFor('reason');
        $this->postJson("{$url}/retire", ['reason' => 'بيعت'])->assertOk()->assertJsonPath('data.state.label', 'خارج الاستعمال')->assertJsonPath('data.retire_reason', 'بيعت');
        $this->postJson("{$url}/retire", ['reason' => 'مرة ثانية'])->assertConflict()->assertJsonPath('message', 'هذا الغرض خارج الاستعمال أصلاً.');
        $this->postJson("{$url}/restore")->assertOk()->assertJsonPath('data.state.label', 'متاح')->assertJsonPath('data.retire_reason', null);
        $this->assertTrue(AuditLog::query()->where('auditable_type', 'custody_item')->get()->contains(static fn (AuditLog $log): bool => ($log->new_values['retire_reason'] ?? null) === 'بيعت'));

        $holder = $this->leaver();
        $handover = $this->handed($holder, item: $item);
        $this->postJson("{$url}/retire", ['reason' => 'بيعت'])->assertConflict()->assertJsonPath('message', "هذا الغرض مع {$holder->full_name}. سجّل إعادته أولاً.");

        $handover->update(['status' => HandoverStatus::Lost]);
        $item->update(['state' => ItemState::Lost]);
        $this->postJson("{$url}/retire", ['reason' => 'بيعت'])->assertConflict()->assertJsonPath('message', 'هذا الغرض مسجّل مفقوداً.');
        $this->postJson("{$url}/restore")->assertOk()->assertJsonPath('data.state.label', 'متاح');
    }

    public function test_deleting(): void
    {
        $this->finance();
        $new = $this->item();
        $used = $this->item();
        $this->handed($this->leaver(), ['status' => HandoverStatus::Cancelled], $used);

        $this->deleteJson("/api/custody/items/{$new->id}")->assertOk();
        $this->assertModelMissing($new);
        $this->deleteJson("/api/custody/items/{$used->id}")->assertConflict()->assertJsonPath('message', 'سُلّم هذا الغرض من قبل، فلا يُحذف. أخرجه من الاستعمال.');
        $this->assertModelExists($used);
    }

    public function test_not_ones_own(): void
    {
        $me = $this->finance();
        $held = $this->handed($me->employee)->item;
        $lost = $this->handed($me->employee, ['status' => HandoverStatus::Lost])->item;

        $theirs = $this->handed($this->administrator()->employee)->item;
        $this->patchJson("/api/custody/items/{$theirs->id}", ['value' => 1])->assertForbidden();

        Sanctum::actingAs($me);
        $this->patchJson("/api/custody/items/{$held->id}", ['value' => 1])->assertForbidden()->assertJsonPath('message', 'عهدتك يسجّلها شخص آخر.');
        $this->postJson("/api/custody/items/{$lost->id}/restore")->assertForbidden();
        $this->patchJson("/api/custody/items/{$lost->id}", ['value' => 1])->assertForbidden();

        $this->finance();
        $this->patchJson("/api/custody/items/{$held->id}", ['value' => 1])->assertOk();
        $this->postJson("/api/custody/items/{$lost->id}/restore")->assertOk();
    }

    public function test_who_may(): void
    {
        $item = $this->item();
        $this->viewer();
        $this->getJson('/api/custody/options')->assertOk()
            ->assertJsonCount(7, 'data.types')
            ->assertJsonPath('data.types.3', ['value' => 4, 'label' => 'سيارة', 'number_label' => 'رقم اللوحة'])
            ->assertJsonPath('data.handing_conditions.*.label', ['جديد', 'جيد', 'فيه عيوب'])
            ->assertJsonPath('data.return_conditions.*.label', ['جيد', 'فيه عيوب', 'تالف'])
            ->assertJsonPath('data.kinds.*.value', [1, 2])
            ->assertJsonPath('data.statement', 'استلمت ما يلي، وهو في عهدتي حتى أعيده.');
        $this->postJson('/api/custody/items', ['type' => 1, 'name' => 'Dell'])->assertForbidden();
        $this->patchJson("/api/custody/items/{$item->id}", ['name' => 'Dell'])->assertForbidden();
        $this->deleteJson("/api/custody/items/{$item->id}")->assertForbidden();
        $this->postJson("/api/custody/items/{$item->id}/retire", ['reason' => 'بيع'])->assertForbidden();
        $this->postJson("/api/custody/items/{$item->id}/restore")->assertForbidden();

        $this->finance();
        $this->getJson('/api/custody/options')->assertOk();

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company, null, Employee::factory()->create()->id);
        $this->getJson('/api/custody/options')->assertForbidden();
    }
}
