<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The filters that open the numbers of HR's home (its design §5). */
class EmployeeListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Department $division;

    private Department $section;

    private Department $office;

    protected function setUp(): void
    {
        parent::setUp();

        $unit = static fn (string $name, DepartmentLevel $level, ?Department $parent = null): Department => Department::create(['name' => $name, 'level' => $level, 'parent_id' => $parent?->id]);
        $top = $unit('الإدارة العامة', DepartmentLevel::GeneralAdministration);
        $this->division = $unit('إدارة أ', DepartmentLevel::Division, $top);
        $this->section = $unit('قسم أ', DepartmentLevel::Section, $this->division);
        $this->office = $unit('مكتب أ', DepartmentLevel::Office, $this->section);
    }

    private function hr(): void
    {
        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
    }

    /** @param  array<string, mixed>  $with */
    private function person(string $name, array $with = []): Employee
    {
        return Employee::factory()->create(['first_name' => $name, 'department_id' => $this->division->id, ...$with]);
    }

    /** @return list<string> first names, in order */
    private function named(string $query): array
    {
        $names = $this->getJson('/api/hr/employees?per_page=100&'.$query)->assertOk()->json('data.*.first_name');
        sort($names);

        return $names;
    }

    public function test_employed_leaves_out_who_left(): void
    {
        $this->hr();
        $this->person('active');
        $this->person('suspended', ['status' => EmployeeStatus::Suspended]);
        $this->person('left', ['status' => EmployeeStatus::Terminated, 'termination_date' => '2026-05-01']);

        $this->assertSame(['active', 'suspended'], $this->named('employed=1'));
        $this->assertContains('left', $this->named('employed=0'));
        $this->assertSame($this->named(''), $this->named('employed=0'));
        $this->assertSame([], $this->named('employed=1&status=3'));
    }

    public function test_by_employment_type(): void
    {
        $this->hr();
        $this->person('contracted', ['employment_type' => EmploymentType::Contracted]);
        $this->person('tenured', ['employment_type' => EmploymentType::Tenured]);
        $this->person('unknown', ['employment_type' => null]);

        $this->assertSame(['contracted'], $this->named('employment_type=1'));
    }

    public function test_by_hire_date(): void
    {
        $this->hr();
        foreach (['2026-05-31', '2026-06-01', '2026-06-30', '2026-07-01'] as $day) {
            $this->person($day, ['hire_date' => $day]);
        }
        $this->person('unknown', ['hire_date' => null]);

        $this->assertSame(['2026-06-01', '2026-06-30'], $this->named('hired_from=2026-06-01&hired_to=2026-06-30'));
        $this->assertSame(['2026-07-01'], $this->named('hired_from=2026-07-01'));
        $this->assertSame(['2026-05-31'], $this->named('hired_to=2026-05-31'));
    }

    public function test_a_unit_with_what_is_under_it(): void
    {
        $this->person('division');
        $this->person('section', ['department_id' => $this->section->id]);
        $this->person('office', ['department_id' => $this->office->id]);
        $unit = 'department_id='.$this->division->id;

        $this->hr();
        $this->assertSame(['division'], $this->named($unit));
        $this->assertSame(['division'], $this->named($unit.'&with_sub_units=0'));
        $this->assertSame(['division', 'office', 'section'], $this->named($unit.'&with_sub_units=1'));

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Unit, $this->section->id);
        $this->assertNotContains('division', $this->named($unit.'&with_sub_units=1'));
        $this->assertContains('section', $this->named($unit.'&with_sub_units=1'));
    }

    public function test_bad_values_are_refused(): void
    {
        $this->hr();

        foreach ([
            'employment_type' => 'employment_type=9',
            'hired_to'        => 'hired_from=2026-06-02&hired_to=2026-06-01',
            'hired_from'      => 'hired_from=1/1',
            'employed'        => 'employed=maybe',
            'with_sub_units'  => 'with_sub_units=maybe',
        ] as $field => $query) {
            $this->getJson('/api/hr/employees?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }
}
