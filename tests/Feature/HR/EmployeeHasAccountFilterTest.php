<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `?has_account=` on the employee list: whether the employee can sign in.
 *
 * The dashboard's pickers for a document's recipient and for a reassigned
 * approver list only people who can act, since the server refuses the rest
 * («… لا يملك حساباً فعّالاً», «… لديه حساب فعّال»). Found on the browser walk
 * of 2026-12-01: the recipient picker offered an employee with no login.
 */
class EmployeeHasAccountFilterTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, Employee> */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();

        $unit = Department::create([
            'name' => 'الإدارة العامة', 'code' => 'GM',
            'level' => DepartmentLevel::cases()[0]->value, 'parent_id' => null,
        ]);

        $this->people = [
            'active'   => Employee::factory()->create(['department_id' => $unit->id]),
            'disabled' => Employee::factory()->create(['department_id' => $unit->id]),
            'none'     => Employee::factory()->create(['department_id' => $unit->id]),
        ];

        User::factory()->create(['employee_id' => $this->people['active']->id, 'is_active' => true]);
        User::factory()->create(['employee_id' => $this->people['disabled']->id, 'is_active' => false]);

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
    }

    /** @return array<int, int> */
    private function idsFor(string $query): array
    {
        $response = $this->getJson('/api/hr/employees?per_page=100&'.$query)->assertOk();

        return collect($response->json('data'))->pluck('id')
            ->intersect(collect($this->people)->pluck('id'))
            ->sort()->values()->all();
    }

    public function test_has_account_lists_only_employees_who_can_sign_in(): void
    {
        $this->assertSame([$this->people['active']->id], $this->idsFor('has_account=1'));
    }

    public function test_without_account_lists_the_disabled_and_the_accountless(): void
    {
        $expected = collect([$this->people['disabled']->id, $this->people['none']->id])->sort()->values()->all();

        $this->assertSame($expected, $this->idsFor('has_account=0'));
    }

    /**
     * A deleted account cannot sign in, even while `is_active` is still set
     * (the final review, 2026-12-01: the raw subquery ignored `deleted_at`).
     */
    public function test_a_deleted_account_counts_as_none(): void
    {
        $deleted = Employee::factory()->create(['department_id' => $this->people['active']->department_id]);
        User::factory()->create(['employee_id' => $deleted->id, 'is_active' => true])->delete();
        $this->people['deleted'] = $deleted;

        $this->assertSame([$this->people['active']->id], $this->idsFor('has_account=1'));
        $this->assertContains($deleted->id, $this->idsFor('has_account=0'));
    }

    public function test_no_filter_lists_everyone(): void
    {
        $this->assertCount(3, $this->idsFor('page=1'));
    }

    public function test_an_unknown_value_is_refused_by_name(): void
    {
        $this->getJson('/api/hr/employees?has_account=maybe')
            ->assertUnprocessable()
            ->assertJsonPath('errors.has_account.0', 'قيمة تصفية الحساب غير صحيحة.');
    }
}
