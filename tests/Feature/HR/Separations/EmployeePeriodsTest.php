<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /api/hr/employees/{employee}/periods (end-of-service design §10, §12). */
class EmployeePeriodsTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function periods(Employee $employee): array
    {
        return $this->getJson("/api/hr/employees/{$employee->id}/periods")->assertOk()->json('data');
    }

    public function test_the_periods(): void
    {
        $employee = $this->returned('2020-01-10', '2024-02-01');
        [$first] = $employee->pastPeriods()->get()->all();
        $this->hr();

        $this->assertSame([
            'first_hired_on' => '2020-01-01',
            'periods'        => [
                ['from' => '2020-01-01', 'to' => '2020-01-10', 'days' => 10, 'current' => false, 'separation_id' => $first->id, 'reason' => ['value' => 1, 'label' => 'استقالة']],
                ['from' => '2024-02-01', 'to' => null, 'days' => null, 'current' => true, 'separation_id' => null, 'reason' => null],
            ],
        ], $this->periods($employee));

        $second = $this->leftOn($employee, '2024-02-29');
        $data = $this->periods($employee);
        $this->assertSame([[false, 10], [false, 29]], array_map(static fn (array $one): array => [$one['current'], $one['days']], $data['periods']));
        $this->assertSame([$first->id, $second->id], array_column($data['periods'], 'separation_id'));

        $this->assertSame(['first_hired_on' => '2020-01-01', 'periods' => [
            ['from' => '2020-01-01', 'to' => null, 'days' => null, 'current' => true, 'separation_id' => null, 'reason' => null],
        ]], $this->periods($this->leaver()));
    }

    public function test_the_reason_needs_the_permission(): void
    {
        $employee = $this->returned('2020-01-10', '2024-02-01');

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
        $this->assertSame(['from', 'to', 'days', 'current'], array_keys($this->periods($employee)['periods'][0]));

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Unit, $this->leaver()->department_id);
        $this->getJson("/api/hr/employees/{$employee->id}/periods")->assertForbidden();
        $this->actingAsScopedUser(['hr.separations.manage'], ScopeType::Company);
        $this->getJson("/api/hr/employees/{$employee->id}/periods")->assertForbidden();
    }

    public function test_ones_own_periods(): void
    {
        $employee = $this->returned('2020-01-10', '2024-02-01');
        $this->separationOf($employee, $this->day(20));
        $this->hr(employee: $employee);

        $periods = $this->periods($employee)['periods'];
        $this->assertSame([['from' => '2020-01-01', 'to' => '2020-01-10', 'days' => 10, 'current' => false], ['from' => '2024-02-01', 'to' => null, 'days' => null, 'current' => true]], $periods);
    }
}
