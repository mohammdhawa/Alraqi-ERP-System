<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemCondition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** An item's page, and the section on an employee's record (custody design §9, §12). */
class ReadCustodyTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_an_items_page(): void
    {
        $item = $this->item(['name' => 'Dell 5420', 'note' => 'من المستودع', 'value' => '450']);
        $first = $this->signed($this->leaver(), ['status' => HandoverStatus::Returned, 'returned_on' => $this->day(-9), 'handed_on' => $this->day(-20), 'return_condition' => ItemCondition::Good, 'return_note' => 'تأخر'], $item);
        $now = $this->signed($this->leaver(), [], $item);
        $incident = $this->incident($now);
        $deduction = $this->deduction($incident, DeductionStatus::Waiting);
        $finance = $this->finance();
        $url = "/api/custody/items/{$item->id}";

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.name', 'Dell 5420')
            ->assertJsonPath('data.note', 'من المستودع')
            ->assertJsonPath('data.current.id', $now->id)
            ->assertJsonPath('data.handovers.*.id', [$now->id, $first->id])
            ->assertJsonPath('data.handovers.0.signed_text.name', 'Dell 5420')
            ->assertJsonPath('data.handovers.0.incidents.0.id', $incident->id)
            ->assertJsonPath('data.handovers.0.incidents.0.settlement', 'waiting')
            ->assertJsonPath('data.handovers.0.incidents.0.deductions.0.id', $deduction->id)
            ->assertJsonPath('data.handovers.1.return_note', 'تأخر')
            ->assertJsonPath('data.others', false)
            ->assertJsonPath('data.can', $this->can('edit', 'take_back', 'report'));

        $now->update(['status' => HandoverStatus::Returned, 'returned_on' => $this->day()]);
        $item->fresh()->update(['state' => 2]);
        $this->getJson($url)->assertJsonPath('data.current', null)->assertJsonPath('data.can', $this->can('edit', 'hand_over', 'report', 'retire'));
        $item->fresh()->update(['state' => 4]);
        $this->getJson($url)->assertJsonPath('data.can', $this->can('edit', 'report', 'restore'));
        $fresh = $this->item();
        $this->getJson("/api/custody/items/{$fresh->id}")->assertOk()->assertJsonPath('data.handovers', [])->assertJsonPath('data.can', $this->can('edit', 'hand_over', 'retire', 'delete'));

        $mine = $this->signed($finance->employee, ['return_note' => 'سرّ'], $this->item(['note' => 'سرّ']));
        $page = $this->getJson("/api/custody/items/{$mine->item_id}")->assertOk()->assertJsonPath('data.can', $this->can())->assertJsonMissingPath('data.note');
        $this->assertStringNotContainsString('سرّ', (string) json_encode($page->json(), JSON_UNESCAPED_UNICODE));
        $mistake = $this->handed($finance->employee, ['status' => HandoverStatus::Cancelled, 'cancel_reason' => 'سرّ']);
        $this->getJson("/api/custody/items/{$mistake->item_id}")->assertOk()->assertJsonPath('data.handovers', [])->assertJsonPath('data.others', false);

        $this->viewer();
        $this->getJson($url)->assertOk()->assertJsonPath('data.can', $this->can());
    }

    /** What someone had in another unit is not theirs to read (plan K8). */
    public function test_an_item_that_passed_between_units(): void
    {
        $near = $this->unit('المشاريع');
        $item = $this->item();
        $there = $this->leaver(['first_name' => 'غريب']);
        $ours = $this->signed($this->leaver(['department_id' => $near->id]), ['status' => HandoverStatus::Returned, 'returned_on' => $this->day(-9), 'handed_on' => $this->day(-20)], $item);
        $this->signed($there, [], $item);
        $this->viewer(ScopeType::Unit, $near->id);

        $page = $this->getJson("/api/custody/items/{$item->id}")->assertOk()
            ->assertJsonPath('data.handovers.*.id', [$ours->id])->assertJsonPath('data.others', true)->assertJsonPath('data.current', null);
        $this->assertStringNotContainsString('غريب', (string) json_encode($page->json(), JSON_UNESCAPED_UNICODE));

        $this->getJson("/api/custody/items/{$this->signed($there)->item_id}")->assertForbidden();
        $this->getJson("/api/custody/items/{$this->item()->id}")->assertForbidden();
        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->getJson("/api/custody/items/{$item->id}")->assertForbidden();
    }

    public function test_a_person_transferred(): void
    {
        $old = $this->unit('المشاريع');
        $new = $this->unit('المالية');
        $person = $this->leaver(['department_id' => $old->id]);
        $handover = $this->signed($person);
        $person->update(['department_id' => $new->id]);

        $this->viewer(ScopeType::Unit, $new->id);
        $this->getJson("/api/custody/items/{$handover->item_id}")->assertOk();
        $this->getJson("/api/hr/employees/{$person->id}/custody")->assertOk()->assertJsonPath('data.current.0.id', $handover->id);
        $this->viewer(ScopeType::Unit, $old->id);
        $this->getJson("/api/custody/items/{$handover->item_id}")->assertForbidden();
        $this->getJson("/api/hr/employees/{$person->id}/custody")->assertForbidden();
    }

    public function test_an_employees_record(): void
    {
        $person = $this->leaver();
        $awaiting = $this->handed($person);
        $signed = $this->signed($person);
        $returned = $this->signed($person, ['status' => HandoverStatus::Returned, 'returned_on' => $this->day()]);
        $cancelled = $this->handed($person, ['status' => HandoverStatus::Cancelled]);
        $this->incident($returned, ['no_deduction_reason' => 'سرّ']);
        $url = "/api/hr/employees/{$person->id}/custody";

        $this->finance();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.current.*.id', [$signed->id, $awaiting->id])
            ->assertJsonPath('data.past.*.id', [$cancelled->id, $returned->id])
            ->assertJsonPath('data.past.1.incidents.0.no_deduction_reason', 'سرّ')
            ->assertJsonPath('data.can', ['manage' => true]);
        $this->viewer();
        $this->getJson($url)->assertOk()->assertJsonPath('data.can', ['manage' => false]);

        Sanctum::actingAs($person->user);
        $mine = $this->getJson($url)->assertOk()->assertJsonPath('data.past.*.id', [$returned->id])->assertJsonPath('data.can', ['manage' => false]);
        $this->assertStringNotContainsString('سرّ', (string) json_encode($mine->json(), JSON_UNESCAPED_UNICODE));
        $this->getJson("/api/hr/employees/{$this->leaver()->id}/custody")->assertForbidden();

        $finance = $this->finance();
        $this->getJson("/api/hr/employees/{$finance->employee_id}/custody")->assertOk()->assertJsonPath('data.can', ['manage' => false]);
    }

    /** @return array<string, bool> */
    private function can(string ...$yes): array
    {
        $all = ['edit', 'hand_over', 'take_back', 'report', 'retire', 'restore', 'delete'];

        return array_combine($all, array_map(static fn (string $one): bool => in_array($one, $yes, true), $all));
    }
}
