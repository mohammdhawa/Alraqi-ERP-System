<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Requests\Enums\AttachmentRule;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Models\AdministrativeRequestType;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * What the administrative requests' tests share: المدير العام over HR and one
 * other unit, each with its manager, and one employee in the other unit.
 */
trait RequestFixtures
{
    protected Employee $gm;

    protected Employee $hrManager;

    protected Employee $manager;

    protected Employee $staff;

    protected Department $hrUnit;

    protected Department $unit;

    protected function company(): void
    {
        $root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->hrUnit = Department::create(['name' => 'الموارد البشرية', 'code' => 'HR', 'level' => 2, 'parent_id' => $root->id]);
        $this->unit = Department::create(['name' => 'المشاريع', 'level' => 2, 'parent_id' => $root->id]);

        $this->gm = $this->employee($root);
        $this->hrManager = $this->employee($this->hrUnit);
        $this->manager = $this->employee($this->unit);
        $this->staff = $this->employee($this->unit);

        $root->update(['manager_id' => $this->gm->id]);
        $this->hrUnit->update(['manager_id' => $this->hrManager->id]);
        $this->unit->update(['manager_id' => $this->manager->id]);
    }

    protected function employee(Department $unit, array $with = []): Employee
    {
        $employee = Employee::factory()->create(['department_id' => $unit->id, 'hire_date' => '2020-01-01', ...$with]);
        User::factory()->create(['employee_id' => $employee->id, 'must_change_password' => false]);

        return $employee->refresh();
    }

    protected function accountOf(Employee $employee): User
    {
        return User::query()->where('employee_id', $employee->id)->sole();
    }

    protected function as(Employee $employee): User
    {
        Sanctum::actingAs($user = $this->accountOf($employee));

        return $user;
    }

    protected function typeOf(RequestKind $kind): AdministrativeRequestType
    {
        return AdministrativeRequestType::query()->where('key', $kind)->sole();
    }

    /** One HR added: the HR manager decides it, and it takes no file, unless said. */
    protected function addedType(array $with = []): AdministrativeRequestType
    {
        return AdministrativeRequestType::create([
            'name'       => 'طلب '.uniqid(),
            'route'      => ['hr'],
            'attachment' => AttachmentRule::None,
            ...$with,
        ])->refresh();
    }

    protected function send(Employee $employee, AdministrativeRequestType $type, array $body = []): TestResponse
    {
        $this->as($employee);

        return $this->post('/api/me/requests', ['type_id' => $type->id, ...$body], ['Accept' => 'application/json']);
    }

    /** One sent and waiting: a general request unless said. */
    protected function sent(?Employee $employee = null, ?AdministrativeRequestType $type = null, array $body = ['text' => 'نص الطلب']): AdministrativeRequest
    {
        $id = $this->send($employee ?? $this->staff, $type ?? $this->typeOf(RequestKind::General), $body)->assertCreated()->json('data.id');

        return AdministrativeRequest::query()->findOrFail($id);
    }

    /** Through the approvals' own endpoints. */
    protected function decide(AdministrativeRequest $request, Employee $by, bool $approve, ?string $note = null): TestResponse
    {
        $this->as($by);
        $approval = $request->approval()->sole();
        $step = $approval->steps()->where('approver_id', $by->id)->orderByDesc('step_order')->firstOrFail();

        return $this->postJson("/api/approvals/{$approval->id}/steps/{$step->id}/".($approve ? 'approve' : 'reject'), ['note' => $note]);
    }

    protected function reader(ScopeType $scope = ScopeType::Company, ?int $unitId = null, array $extra = []): User
    {
        return $this->actingAsScopedUser(['hr.requests.view', ...$extra], $scope, $unitId, Employee::factory()->create()->id);
    }
}
