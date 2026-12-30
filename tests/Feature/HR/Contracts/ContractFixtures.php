<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use Tests\Feature\HR\Papers\PaperFixtures;

/** What the contracts' tests share. */
trait ContractFixtures
{
    use PaperFixtures;

    /** An HR account of an employee's own, acting, with the contracts permission and any more. */
    protected function contractsUser(array $extra = [], ScopeType $scope = ScopeType::Company, ?int $unitId = null, ?Employee $employee = null): User
    {
        return $this->actingAsScopedUser(
            ['hr.employees.view', 'hr.contracts.manage', ...$extra],
            $scope,
            $unitId,
            ($employee ?? $this->needless())->id,
        );
    }

    /** An employee H9 asks a dated contract of. */
    protected function contracted(array $with = []): Employee
    {
        return Employee::factory()->create(['employment_type' => EmploymentType::Contracted, ...$with]);
    }

    /** An employee nobody asks a contract of, so in no list. */
    protected function needless(array $with = []): Employee
    {
        return Employee::factory()->create(['employment_type' => EmploymentType::Collective, ...$with]);
    }

    protected function contractOf(Employee $employee, string $from, ?string $to, array $extra = []): EmployeeContract
    {
        return EmployeeContract::create([
            'employee_id' => $employee->id,
            'kind'        => $to === null ? ContractKind::Open : ContractKind::Short,
            'starts_on'   => $from,
            'ends_on'     => $to,
            ...$extra,
        ]);
    }

    protected function accountOf(Employee $employee): User
    {
        return User::factory()->create(['employee_id' => $employee->id, 'must_change_password' => false]);
    }

    /** @return array{0: Department, 1: Employee, 2: User, 3: Employee} a unit, its head, the head's account, and a contracted employee in it */
    protected function managed(string $name = 'إدارة المشاريع'): array
    {
        $unit = $this->unit($name);
        $head = $this->needless(['department_id' => $unit->id]);
        $unit->update(['manager_id' => $head->id]);

        return [$unit, $head, $this->accountOf($head), $this->contracted(['department_id' => $unit->id])];
    }
}
