<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Enums\ItemType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GET /api/custody: the seven tabs, their counts and who sees what in them (custody design §9, §12). */
class CustodyPageTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_the_tabs(): void
    {
        $unit = $this->unit('المشاريع');
        $ahmad = $this->leaver(['first_name' => 'أحمد', 'last_name' => 'الحمصي', 'department_id' => $unit->id]);
        $gone = $this->leaver();
        $signed = $this->signed($ahmad, [], $this->item(['name' => 'Dell 5420', 'number' => '7XK12', 'value' => '450']));
        $awaiting = $this->handed($ahmad, ['handed_on' => null], $this->item(['type' => ItemType::Car, 'name' => 'Kia Rio']));
        $objected = $this->handed($this->leaver(), ['status' => HandoverStatus::Objected, 'objection' => 'الرقم خطأ']);
        $left = $this->signed($gone);
        $this->leftOn($gone, $this->day(-1));
        $available = $this->item();
        $retired = $this->item(['state' => ItemState::Retired, 'retire_reason' => 'قديم']);
        $lost = $this->signed($ahmad, ['status' => HandoverStatus::Lost]);
        $undecided = $this->incident($lost, ['kind' => IncidentKind::Lost, 'happened_on' => $this->day(-3)]);
        $waiting = $this->incident($signed, ['happened_on' => $this->day(-2)]);
        $this->deduction($waiting, DeductionStatus::Rejected);
        $live = $this->deduction($waiting, DeductionStatus::Waiting, ['amount' => '30']);
        $approved = $this->incident($signed, ['happened_on' => $this->day(-1)]);
        $this->deduction($approved, DeductionStatus::Approved);
        $this->deduction($this->incident($signed), DeductionStatus::Taken);
        $this->incident($signed, ['no_deduction_reason' => 'قديم']);
        $mistake = $this->handed($ahmad, ['status' => HandoverStatus::Cancelled], $available);
        $this->incident($mistake);   // recorded, and then the handover turned out to be a mistake
        $this->finance();

        $this->assertTabs('', [
            'with_employees' => [$left->item_id, $objected->item_id, $awaiting->item_id, $signed->item_id],
            'unsigned'       => [$objected->item_id, $awaiting->item_id],
            'left'           => [$left->item_id],
            'available'      => [$available->id],
            'lost'           => [$lost->item_id],
            'deductions'     => [$approved->id, $waiting->id, $undecided->id],
            'retired'        => [$retired->id],
        ]);
        $this->assertTabs('type=4', ['with_employees' => [$awaiting->item_id], 'unsigned' => [$awaiting->item_id]]);
        $this->assertTabs("department_id={$unit->id}", [
            'with_employees' => [$awaiting->item_id, $signed->item_id], 'unsigned' => [$awaiting->item_id],
            'lost'           => [$lost->item_id], 'deductions' => [$approved->id, $waiting->id, $undecided->id],
        ]);
        $this->assertTabs('search='.urlencode('7xk 12'), ['with_employees' => [$signed->item_id], 'deductions' => [$approved->id, $waiting->id]]);
        $this->assertTabs('search='.urlencode('kia'), ['with_employees' => [$awaiting->item_id], 'unsigned' => [$awaiting->item_id]]);
        $this->assertTabs('search='.urlencode('أحمد حمصي'), [
            'with_employees' => [$awaiting->item_id, $signed->item_id], 'unsigned' => [$awaiting->item_id],
            'lost'           => [$lost->item_id], 'deductions' => [$approved->id, $waiting->id, $undecided->id],
        ]);
        $this->assertTabs('search='.urlencode('%'), []);

        $this->getJson('/api/custody')
            ->assertExactJsonStructure(['success', 'message', 'data' => ['*' => ['id', 'type', 'name', 'number', 'value', 'state', 'holder', 'handover']], 'meta', 'counts'])
            ->assertJsonPath('data.3.holder', ['id' => $ahmad->id, 'full_name' => $ahmad->full_name, 'employee_number' => $ahmad->employee_number, 'department' => ['id' => $unit->id, 'name' => 'المشاريع']])
            ->assertJsonPath('data.3.value', '450.00')
            ->assertJsonPath('data.3.handover.id', $signed->id)
            ->assertJsonPath('data.2.handover.handed_on', null)
            ->assertJsonPath('data.1.handover.objection', 'الرقم خطأ');
        $this->getJson('/api/custody?tab=lost')->assertJsonPath('data.0.holder.id', $ahmad->id)->assertJsonPath('data.0.handover.id', $lost->id);
        $this->getJson('/api/custody?tab=available')->assertJsonPath('data.0.holder', null)->assertJsonPath('data.0.handover', null);
        $this->getJson('/api/custody?tab=deductions')
            ->assertJsonPath('data.*.settlement', ['approved', 'waiting', 'undecided'])
            ->assertJsonPath('data.1.deduction', ['id' => $live->id, 'amount' => '30.00', 'state' => DeductionStatus::Waiting->toArray()])
            ->assertJsonPath('data.1.item.name', 'Dell 5420')
            ->assertJsonPath('data.1.employee.id', $ahmad->id)
            ->assertJsonPath('data.2.deduction', null);
    }

    public function test_what_is_asked_wrongly(): void
    {
        $this->finance();
        $this->getJson('/api/custody?tab=other')->assertUnprocessable()->assertJsonValidationErrorFor('tab');
        $this->getJson('/api/custody?type=9')->assertUnprocessable()->assertJsonValidationErrorFor('type');

        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->getJson('/api/custody')->assertForbidden();
        $this->getJson('/api/custody/export')->assertForbidden();
    }

    public function test_a_reader_of_some_units(): void
    {
        $near = $this->unit('المشاريع');
        $far = $this->unit('المالية');
        $ours = $this->leaver(['department_id' => $near->id, 'first_name' => 'سعاد']);
        $theirs = $this->leaver(['department_id' => $far->id, 'first_name' => 'سعاد']);
        $with = $this->signed($ours);
        $lost = $this->signed($ours, ['status' => HandoverStatus::Lost]);
        $incident = $this->incident($lost, ['kind' => IncidentKind::Lost]);
        $this->signed($theirs);
        $this->incident($this->signed($theirs, ['status' => HandoverStatus::Lost]), ['kind' => IncidentKind::Lost]);
        $this->item();
        $this->viewer(ScopeType::Unit, $near->id);

        foreach (['', 'search='.urlencode('سعاد')] as $query) {
            $this->assertTabs($query, ['with_employees' => [$with->item_id], 'unsigned' => [], 'left' => [], 'lost' => [$lost->item_id], 'deductions' => [$incident->id]], exactly: true);
        }
        $this->assertTabs("department_id={$far->id}", ['with_employees' => [], 'unsigned' => [], 'left' => [], 'lost' => [], 'deductions' => []], exactly: true);
        foreach (['available', 'retired'] as $tab) {
            $this->getJson("/api/custody?tab={$tab}")->assertForbidden();
            $this->getJson("/api/custody/export?tab={$tab}")->assertForbidden();
        }

        $this->viewer();
        $this->assertCount(7, $this->getJson('/api/custody?tab=available')->assertOk()->json('counts'));
    }

    public function test_a_lost_item_that_was_found_and_lost_again(): void
    {
        $near = $this->unit('المشاريع');
        $item = $this->item();
        $this->signed($this->leaver(['department_id' => $near->id]), ['status' => HandoverStatus::Lost], $item);
        $last = $this->signed($this->leaver(), ['status' => HandoverStatus::Lost], $item);

        $this->finance();
        $this->assertSame([$last->employee_id], $this->getJson('/api/custody?tab=lost')->json('data.*.holder.id'));
        $this->viewer(ScopeType::Unit, $near->id);
        $this->assertSame([], $this->getJson('/api/custody?tab=lost')->json('data'));
    }

    public function test_the_queries_do_not_grow(): void
    {
        $add = fn () => $this->deduction($this->incident($this->signed($this->leaver())), DeductionStatus::Waiting);
        $count = function (string $tab): int {
            $this->finance();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/custody?tab={$tab}&per_page=50")->assertOk();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 5) as $ignored) {
            $add();
        }
        $few = [$count('with_employees'), $count('deductions')];
        foreach (range(1, 10) as $ignored) {
            $add();
        }

        $this->assertSame($few, [$count('with_employees'), $count('deductions')]);
    }

    /** Each tab's rows, and that the counts say the same. A tab left out is empty. */
    private function assertTabs(string $query, array $expected, bool $exactly = false): void
    {
        $tabs = $exactly ? array_keys($expected) : ['with_employees', 'unsigned', 'left', 'available', 'lost', 'deductions', 'retired'];
        foreach ($tabs as $tab) {
            $page = $this->getJson("/api/custody?tab={$tab}&{$query}")->assertOk();
            $ids = array_column($page->json('data'), $tab === 'deductions' ? 'incident_id' : 'id');
            $this->assertSame($expected[$tab] ?? [], $ids, "{$tab} {$query}");
            $this->assertSame(array_map(static fn (string $one): int => count($expected[$one] ?? []), array_combine($tabs, $tabs)), $page->json('counts'), $query);
        }
    }
}
