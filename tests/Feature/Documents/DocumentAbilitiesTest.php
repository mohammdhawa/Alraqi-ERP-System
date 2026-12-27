<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET /api/me/documents-abilities: what the documents screens may offer the
 * caller, so the dashboard hides what the server would refuse. The server
 * stays the check.
 */
class DocumentAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    private Department $root;

    private Department $hr;

    private Department $hrSection;

    private Department $finance;

    private Department $accounts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->hr = Department::create([
            'name'      => 'إدارة الموارد البشرية',
            'code'      => config('leave.hr_unit_code'),
            'level'     => 2,
            'parent_id' => $this->root->id,
            'sector'    => 1,
        ]);
        $this->hrSection = Department::create(['name' => 'قسم التوظيف', 'level' => 3, 'parent_id' => $this->hr->id]);
        $this->finance = Department::create(['name' => 'إدارة المالية', 'level' => 2, 'parent_id' => $this->root->id, 'sector' => 1]);
        $this->accounts = Department::create(['name' => 'قسم الحسابات', 'level' => 3, 'parent_id' => $this->finance->id]);
    }

    private function accountOf(?Employee $employee): User
    {
        return User::factory()->create(['employee_id' => $employee?->id, 'must_change_password' => false]);
    }

    private function managerOf(Department $unit): User
    {
        $employee = Employee::factory()->create();
        $unit->update(['manager_id' => $employee->id]);

        return $this->accountOf($employee);
    }

    private function abilities(User $user): array
    {
        Sanctum::actingAs($user);

        return $this->getJson('/api/me/documents-abilities')->assertOk()->json('data');
    }

    public function test_a_section_manager_creates_and_reads_no_register(): void
    {
        $data = $this->abilities($this->managerOf($this->accounts));

        $this->assertTrue($data['creates_documents']);
        $this->assertSame(['id' => $this->accounts->id, 'name' => 'قسم الحسابات'], $data['unit']);
        $this->assertSame(['id' => $this->finance->id, 'name' => 'إدارة المالية'], $data['register']);
        $this->assertFalse($data['reads_register']);
        $this->assertFalse($data['sends_to_employees']);
        $this->assertFalse($data['sends_announcements']);
        $this->assertFalse($data['is_system_admin']);
    }

    public function test_a_division_manager_reads_his_own_register(): void
    {
        $data = $this->abilities($this->managerOf($this->finance));

        $this->assertSame($data['unit']['id'], $data['register']['id']);
        $this->assertTrue($data['reads_register']);
    }

    public function test_the_hr_units_manager_sends_to_employees_and_announcements(): void
    {
        $data = $this->abilities($this->managerOf($this->hr));

        $this->assertTrue($data['creates_documents']);
        $this->assertTrue($data['sends_to_employees']);
        $this->assertTrue($data['sends_announcements']);
    }

    public function test_a_manager_under_hr_sends_documents_not_announcements(): void
    {
        $data = $this->abilities($this->managerOf($this->hrSection));

        $this->assertTrue($data['sends_to_employees']);
        $this->assertFalse($data['sends_announcements']);
    }

    public function test_the_administrator_with_no_employee(): void
    {
        $this->seedRbac();
        $admin = $this->accountOf(null);
        $admin->roles()->attach(Role::query()->where('name', User::SUPER_ADMIN_ROLE)->value('id'));

        $data = $this->abilities($admin);

        $this->assertTrue($data['is_system_admin']);
        $this->assertTrue($data['sends_announcements']);
        $this->assertFalse($data['creates_documents']);
        $this->assertFalse($data['sends_to_employees']);
        $this->assertFalse($data['reads_register']);
        $this->assertNull($data['unit']);
        $this->assertNull($data['register']);
    }

    public function test_a_manager_of_an_inactive_unit_creates_nothing(): void
    {
        $user = $this->managerOf($this->accounts);
        $this->accounts->update(['is_active' => false]);

        $data = $this->abilities($user);

        $this->assertFalse($data['creates_documents']);
        $this->assertNull($data['unit']);
        $this->assertNull($data['register']);
    }

    public function test_unit_managers_and_the_general_manager_may_sign_when_sending(): void
    {
        $this->assertTrue($this->abilities($this->managerOf($this->accounts))['signs_when_sending']);
        $this->assertTrue($this->abilities($this->managerOf($this->root))['signs_when_sending']);
    }

    public function test_only_the_roots_manager_is_the_general_manager(): void
    {
        $this->assertTrue($this->abilities($this->managerOf($this->root))['is_general_manager']);
        $this->assertFalse($this->abilities($this->managerOf($this->finance))['is_general_manager']);
    }

    public function test_a_plain_employee_has_no_ability(): void
    {
        $data = $this->abilities($this->accountOf(Employee::factory()->create()));

        $this->assertSame([
            'creates_documents'   => false,
            'signs_when_sending'  => false,
            'unit'                => null,
            'register'            => null,
            'reads_register'      => false,
            'sends_to_employees'  => false,
            'sends_announcements' => false,
            'is_system_admin'     => false,
            'is_general_manager'  => false,
        ], $data);
    }
}
