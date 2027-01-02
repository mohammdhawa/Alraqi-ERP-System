<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Custody\Enums\ItemType;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\HR\Models\Employee;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The custody tables and who reaches them (custody design §9, §13). */
class CustodyTablesTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_two_items_of_one_type_cannot_share_a_number(): void
    {
        $this->item(['number' => null]);
        $this->item(['number' => null]);
        $this->item(['number' => '7XK12']);
        $this->item(['number' => '7XK12', 'type' => ItemType::Phone]);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->item(['number' => '7XK12']);
    }

    public function test_an_item_knows_who_has_it_and_who_lost_it(): void
    {
        $item = $this->item();
        $this->assertNull($item->current);

        $handover = $this->signed($this->leaver(), item: $item);

        $this->assertTrue($item->fresh()->current->is($handover));
        $this->assertTrue($handover->wasSigned());
        $this->assertFalse($this->handed($this->leaver())->wasSigned());
    }

    public function test_recording_it_is_for_the_whole_company_only(): void
    {
        $unit = $this->unit('المالية');
        $user = $this->actingAsScopedUser(['custody.manage', 'custody.view'], ScopeType::Unit, $unit->id);

        $this->assertFalse($user->hasPermission('custody.manage'));
        $this->assertTrue($user->hasPermission('custody.view'));
    }

    public function test_who_reaches_what(): void
    {
        $unit = $this->unit('المشاريع');
        $inside = $this->leaver(['department_id' => $unit->id]);
        $outside = $this->leaver();

        $finance = $this->finance();
        $this->assertTrue(CustodyReach::scope($finance)->isUnrestricted());
        $this->assertTrue(CustodyReach::manages($finance));

        $hr = $this->viewer();
        $this->assertTrue(CustodyReach::scope($hr)->isUnrestricted());
        $this->assertFalse(CustodyReach::manages($hr));

        $manager = $this->viewer(ScopeType::Unit, $unit->id);
        $this->assertTrue(CustodyReach::reads($manager));
        $this->assertTrue(CustodyReach::readsEmployee($manager, $inside));
        $this->assertFalse(CustodyReach::readsEmployee($manager, $outside));

        $nobody = $this->actingAsScopedUser([], ScopeType::Company, null, Employee::factory()->create()->id);
        $this->assertFalse(CustodyReach::reads($nobody));
        $this->assertFalse(CustodyReach::readsEmployee($nobody, $inside));
    }
}
