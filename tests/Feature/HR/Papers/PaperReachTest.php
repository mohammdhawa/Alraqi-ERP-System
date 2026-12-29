<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\Permission;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Support\PaperReach;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who reads which type of paper, over many employees (employee file design §8). */
class PaperReachTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_gate_is_read_by_the_employees_unit(): void
    {
        $root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        [$a, $b] = array_map(static fn (string $name): Department => Department::create(
            ['name' => $name, 'level' => 2, 'parent_id' => $root->id, 'sector' => 1],
        ), ['إدارة أ', 'إدارة ب']);

        $user = $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
        foreach (['hr.employees.viewSalary' => $a, 'hr.employees.viewIdentity' => $b] as $permission => $unit) {
            $role = Role::create(['name' => 'gate-'.uniqid()]);
            $role->permissions()->sync(Permission::where('name', $permission)->pluck('id'));
            $user->roles()->attach($role->id, ['scope_type' => ScopeType::Unit->value, 'scope_department_id' => $unit->id]);
        }
        PermissionCache::flush();

        $types = [EmployeeDocumentType::Cv, EmployeeDocumentType::Passport, EmployeeDocumentType::ShamCash];
        $people = [];
        foreach (['a' => $a, 'b' => $b, 'none' => null] as $name => $unit) {
            $employee = $people[$name] = Employee::factory()->create(['department_id' => $unit?->id]);
            foreach ($types as $type) {
                EmployeeDocument::create(['employee_id' => $employee->id, 'type' => $type, 'file_path' => 'x.pdf']);
            }
        }

        $readable = PaperReach::readable(EmployeeDocument::query(), $user)->orderBy('id')->get()
            ->map(static fn (EmployeeDocument $row): string => array_search($row->employee_id, array_map(static fn (Employee $one): int => $one->id, $people), true).':'.$row->type->name)->all();

        $this->assertSame(['a:Cv', 'a:ShamCash', 'b:Cv', 'b:Passport', 'none:Cv'], $readable);
        $this->assertTrue(PaperReach::mayRead($user, EmployeeDocumentType::ShamCash, $people['a']));
        $this->assertFalse(PaperReach::mayRead($user, EmployeeDocumentType::ShamCash, $people['b']));
        $this->assertFalse(PaperReach::mayRead($user, EmployeeDocumentType::Passport, $people['none']));
        $this->assertTrue(PaperReach::mayRead($user, EmployeeDocumentType::Cv, $people['none']));
    }
}
