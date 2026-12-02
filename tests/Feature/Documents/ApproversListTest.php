<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Pdfs;
use Tests\TestCase;

/**
 * GET /api/documents/approvers: whom the caller may name as approvers of a
 * document between managers, exactly as sending accepts them.
 */
class ApproversListTest extends TestCase
{
    use RefreshDatabase;

    private Department $root;

    private Department $finance;

    private Department $accounts;

    private Department $treasury;

    private Employee $generalManager;

    private Employee $financeManager;

    private Employee $accountsManager;

    private Employee $treasuryManager;

    private User $caller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->finance = Department::create(['name' => 'إدارة المالية', 'level' => 2, 'parent_id' => $this->root->id, 'sector' => 1]);
        $this->accounts = Department::create(['name' => 'قسم الحسابات', 'level' => 3, 'parent_id' => $this->finance->id]);
        $this->treasury = Department::create(['name' => 'قسم الصندوق', 'level' => 3, 'parent_id' => $this->finance->id]);

        $this->generalManager = $this->manage($this->root, 'سامر', 'العام');
        $this->financeManager = $this->manage($this->finance, 'باسل', 'المالي');
        $this->accountsManager = $this->manage($this->accounts, 'أحمد', 'الحسابي');
        $this->treasuryManager = $this->manage($this->treasury, 'تامر', 'الخازن');

        $this->caller = User::query()->where('employee_id', $this->accountsManager->id)->firstOrFail();
    }

    private function manage(Department $unit, string $first, string $last): Employee
    {
        $employee = Employee::factory()->create(['first_name' => $first, 'middle_name' => 'محمد', 'last_name' => $last]);
        $unit->update(['manager_id' => $employee->id]);
        // The engine refuses an approver who cannot sign in (ApproverResolver::ensureCanAct).
        User::factory()->create(['employee_id' => $employee->id, 'must_change_password' => false]);

        return $employee;
    }

    /** @return list<int> */
    private function listedIds(string $query = ''): array
    {
        Sanctum::actingAs($this->caller);

        return array_column($this->getJson('/api/documents/approvers'.$query)->assertOk()->json('data'), 'id');
    }

    public function test_lists_managers_of_active_units_with_their_unit(): void
    {
        Sanctum::actingAs($this->caller);

        $response = $this->getJson('/api/documents/approvers')->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertSame(['id' => $this->finance->id, 'name' => 'إدارة المالية'], $rows[$this->financeManager->id]['unit']);
        $this->assertSame($this->financeManager->full_name, $rows[$this->financeManager->id]['full_name']);
        $this->assertSame($this->financeManager->employee_number, $rows[$this->financeManager->id]['employee_number']);
        $this->assertSame(2, $response->json('meta.total'));
    }

    public function test_leaves_out_the_caller_and_the_general_manager(): void
    {
        $ids = $this->listedIds();

        $this->assertNotContains($this->accountsManager->id, $ids);
        $this->assertNotContains($this->generalManager->id, $ids);
        $this->assertEqualsCanonicalizing([$this->financeManager->id, $this->treasuryManager->id], $ids);
    }

    public function test_leaves_out_an_inactive_units_manager(): void
    {
        $this->treasury->update(['is_active' => false]);

        $this->assertSame([$this->financeManager->id], $this->listedIds());
    }

    public function test_leaves_out_a_deleted_employee(): void
    {
        $this->treasuryManager->delete();

        $this->assertSame([$this->financeManager->id], $this->listedIds());
    }

    public function test_leaves_out_a_manager_not_on_the_job(): void
    {
        $this->treasuryManager->update(['status' => EmployeeStatus::Terminated]);

        $this->assertSame([$this->financeManager->id], $this->listedIds());
    }

    public function test_leaves_out_a_manager_without_an_active_account(): void
    {
        User::query()->where('employee_id', $this->treasuryManager->id)->update(['is_active' => false]);

        $this->assertSame([$this->financeManager->id], $this->listedIds());
    }

    /**
     * A deleted account cannot act, even while `is_active` is still set: the
     * engine (`ApproverResolver::ensureCanAct`, through the model) does not
     * find it. Final review, 2026-12-01.
     */
    public function test_leaves_out_a_manager_whose_account_was_deleted(): void
    {
        User::query()->where('employee_id', $this->treasuryManager->id)->firstOrFail()->delete();

        $this->assertSame([$this->financeManager->id], $this->listedIds());
    }

    public function test_search_by_name_part_or_number(): void
    {
        $this->assertSame([$this->treasuryManager->id], $this->listedIds('?search=الخازن'));
        $this->assertSame([$this->financeManager->id], $this->listedIds('?search='.$this->financeManager->employee_number));
    }

    public function test_a_long_search_is_refused(): void
    {
        Sanctum::actingAs($this->caller);

        $this->getJson('/api/documents/approvers?search='.str_repeat('a', 201))
            ->assertUnprocessable()
            ->assertJsonPath('errors.search.0', 'نص البحث لا يزيد على 200 حرف.');
    }

    public function test_a_non_manager_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create(['employee_id' => Employee::factory()->create()->id, 'must_change_password' => false]));

        $this->getJson('/api/documents/approvers')
            ->assertForbidden()
            ->assertJsonPath('message', 'لا يُنشئ المستندات إلا مدير وحدة تنظيمية.');
    }

    public function test_an_account_with_no_employee_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create(['employee_id' => null, 'must_change_password' => false]));

        $this->getJson('/api/documents/approvers')
            ->assertForbidden()
            ->assertJsonPath('message', 'لا يوجد موظف مرتبط بهذا الحساب.');
    }

    public function test_the_list_matches_what_creation_accepts(): void
    {
        Storage::fake('local');
        $ids = $this->listedIds();

        $this->post('/api/documents', [
            'title'     => 'طلب اعتماد',
            'file'      => UploadedFile::fake()->createWithContent('letter.pdf', Pdfs::plain()),
            'approvers' => $ids,
        ], ['Accept' => 'application/json'])->assertCreated();
    }
}
