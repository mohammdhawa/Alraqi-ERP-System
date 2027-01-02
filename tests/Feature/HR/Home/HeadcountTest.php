<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Home;

use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Support\Headcount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeadcountTest extends TestCase
{
    use RefreshDatabase;

    private function unit(string $name, DepartmentLevel $level, ?Department $parent = null): Department
    {
        return Department::create(['name' => $name, 'level' => $level, 'parent_id' => $parent?->id]);
    }

    private function people(?Department $unit, ?EmploymentType $type, int $many = 1): void
    {
        Employee::factory()->count($many)->create(['department_id' => $unit?->id, 'employment_type' => $type]);
    }

    public function test_divisions_by_employment_type(): void
    {
        $top = $this->unit('الإدارة العامة', DepartmentLevel::GeneralAdministration);
        $b = $this->unit('إدارة ب', DepartmentLevel::Division, $top);
        $a = $this->unit('إدارة أ', DepartmentLevel::Division, $top);
        $section = $this->unit('قسم أ', DepartmentLevel::Section, $a);
        $office = $this->unit('مكتب أ', DepartmentLevel::Office, $a);
        $this->unit('إدارة فارغة', DepartmentLevel::Division, $top);

        $this->people($a, EmploymentType::Contracted);
        $this->people($section, EmploymentType::Tenured, 2);
        $this->people($office, EmploymentType::Tenured);
        $this->people($b, EmploymentType::Collective);
        $this->people($top, EmploymentType::Tenured);
        $this->people(null, null);
        $b->delete();

        $table = Headcount::of(Employee::all(), UnitPath::load());

        $this->assertSame([
            ['value' => 1, 'label' => 'متعاقد'],
            ['value' => 2, 'label' => 'يحتاج تثبيت'],
            ['value' => 3, 'label' => 'جماعة'],
            ['value' => 4, 'label' => 'مثبت'],
            ['value' => null, 'label' => 'غير محدد'],
        ], $table['types']);
        $row = static fn (?Department $unit, bool $under, bool $linked, array $counts): array => [
            'unit'           => $unit?->only(['id', 'name']),
            'with_sub_units' => $under,
            'linked'         => $linked,
            'counts'         => $counts,
            'total'          => array_sum($counts),
        ];
        $this->assertSame([
            $row($a, true, true, [1, 0, 0, 3, 0]),
            $row($b, true, false, [0, 0, 1, 0, 0]),
            $row($top, false, true, [0, 0, 0, 1, 0]),
            $row(null, false, false, [0, 0, 0, 0, 1]),
        ], $table['rows']);
        $this->assertSame(['counts' => [1, 0, 1, 4, 1], 'total' => 7], $table['totals']);
    }

    public function test_no_column_for_a_type_nobody_lacks(): void
    {
        $this->people($this->unit('الإدارة العامة', DepartmentLevel::GeneralAdministration), EmploymentType::Tenured);

        $table = Headcount::of(Employee::all(), UnitPath::load());

        $this->assertCount(4, $table['types']);
        $this->assertSame([0, 0, 0, 1], $table['rows'][0]['counts']);
    }

    public function test_nobody_at_all(): void
    {
        $table = Headcount::of(Employee::all(), UnitPath::load());

        $this->assertSame([], $table['rows']);
        $this->assertSame(['counts' => [0, 0, 0, 0], 'total' => 0], $table['totals']);
    }
}
