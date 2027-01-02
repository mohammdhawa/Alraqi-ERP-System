<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Models\AdministrativeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RequestPageTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company();
    }

    /** @return list<int> */
    private function ids(string $query = ''): array
    {
        return array_column($this->getJson("/api/requests?{$query}")->assertOk()->json('data'), 'id');
    }

    /** @return array<string, int> */
    private function counts(string $query = ''): array
    {
        return $this->getJson("/api/requests?{$query}")->assertOk()->json('counts');
    }

    public function test_with_hr_s_manager(): void
    {
        $this->sent();
        $withHr = $this->sent();
        $this->decide($withHr, $this->manager, true)->assertOk();
        $done = $this->sent();
        $this->decide($done, $this->manager, true)->assertOk();
        $this->decide($done, $this->hrManager, true)->assertOk();

        $this->reader();
        $this->assertSame([$withHr->id], $this->ids('with_hr=1'));
        $this->assertSame([], $this->ids('with_hr=1&state=approved'));
        $this->assertSame(['pending' => 1, 'approved' => 0, 'rejected' => 0, 'withdrawn' => 0], $this->counts('with_hr=1'));
        $this->assertSame(['pending' => 2, 'approved' => 1, 'rejected' => 0, 'withdrawn' => 0], $this->counts('with_hr=0'));
        $this->getJson('/api/requests?with_hr=maybe')->assertUnprocessable()->assertJsonValidationErrors('with_hr');

        $this->hrUnit->update(['manager_id' => null]);
        $this->assertSame([], $this->ids('with_hr=1'));
    }

    public function test_the_page(): void
    {
        $waiting = $this->sent();
        $withHr = $this->sent();
        $this->decide($withHr, $this->manager, true)->assertOk();
        $approved = [$this->sent(), $this->sent()];
        foreach ($approved as $one) {
            $this->decide($one, $this->manager, true)->assertOk();
            $this->decide($one, $this->hrManager, true)->assertOk();
        }
        $refused = $this->sent();
        $this->decide($refused, $this->manager, false, 'لا')->assertOk();
        $taken = $this->sent();
        $this->as($this->staff);
        $this->postJson("/api/approvals/{$taken->approval->id}/withdraw")->assertOk();
        $change = $this->sent($this->hrManager, $this->typeOf(RequestKind::DataChange), ['changes' => ['phone' => '0944000111']]);
        $unused = $this->addedType(['name' => 'لم يُطلب', 'is_active' => false]);
        ($gone = $this->addedType(['name' => 'محذوف']))->delete();

        $this->reader();
        $this->assertSame([$waiting->id, $withHr->id, $change->id], $this->ids());
        $this->assertSame([$approved[1]->id, $approved[0]->id], $this->ids('state=approved'));
        $this->assertSame([$refused->id], $this->ids('state=rejected'));
        $this->assertSame([$taken->id], $this->ids('state=withdrawn'));
        $this->getJson('/api/requests?state=else')->assertUnprocessable();

        $page = $this->getJson('/api/requests')->json();
        $this->assertSame(['pending' => 3, 'approved' => 2, 'rejected' => 1, 'withdrawn' => 1], $page['counts']);
        $this->assertSame([[$this->manager->full_name], [$this->hrManager->full_name], [$this->gm->full_name]], array_column($page['data'], 'waiting_with'));
        $this->assertSame(['نص الطلب', 'نص الطلب', 'الهاتف'], array_column($page['data'], 'summary'));
        $this->assertSame([], $this->getJson('/api/requests?state=rejected')->json('data.0.waiting_with'));
        $names = array_column($page['types'], 'name', 'id');
        $this->assertSame('لم يُطلب', $names[$unused->id]);
        $this->assertArrayNotHasKey($gone->id, $names);

        $type = $this->typeOf(RequestKind::DataChange)->id;
        $this->assertSame([$change->id], $this->ids("type_id={$type}"));
        $this->assertSame(['pending' => 1, 'approved' => 0, 'rejected' => 0, 'withdrawn' => 0], $this->counts("type_id={$type}&state=approved"));
        $this->assertSame([$change->id], $this->ids("department_id={$this->hrUnit->id}"));
        $this->assertSame([$change->id], $this->ids("search={$this->hrManager->employee_number}"));

        $this->reader(ScopeType::Unit, $this->unit->id);
        $this->assertSame([$waiting->id, $withHr->id], $this->ids());
        $this->assertSame(['pending' => 2, 'approved' => 2, 'rejected' => 1, 'withdrawn' => 1], $this->counts());

        // One's own is there, as any other.
        $this->accountOf($this->staff)->roles()->sync($this->actingAsUserWithPermissions(['hr.requests.view'])->roles->modelKeys());
        $this->as($this->staff);
        $this->assertContains($waiting->id, $this->ids());

        $this->as($this->manager);
        $this->getJson('/api/requests')->assertForbidden();
    }

    /** It still waits for somebody, who finds it in their inbox: the page says so too. */
    public function test_of_somebody_deleted(): void
    {
        $request = $this->sent();
        $this->staff->delete();

        $this->reader();
        $this->assertSame([[$request->id], 1], [$this->ids(), $this->counts()['pending']]);
        $this->assertSame($this->staff->full_name, $this->getJson('/api/requests')->json('data.0.employee.full_name'));
        $this->reader(ScopeType::Unit, $this->hrUnit->id);
        $this->assertSame([], $this->ids());
    }

    public function test_the_page_asks_a_fixed_number_of_queries(): void
    {
        $queries = function (): int {
            $this->reader();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/requests?per_page=50')->assertOk()->assertJsonCount(AdministrativeRequest::count(), 'data');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->sent();
        $this->sent($this->hrManager);
        $few = $queries();
        foreach (range(1, 10) as $n) {
            $this->sent($n % 2 ? $this->employee($this->unit) : $this->hrManager, $n % 3 ? null : $this->addedType());
        }

        $this->assertSame($few, $queries());
    }
}
