<?php

declare(strict_types=1);

namespace Tests\Feature\HR;

use App\Modules\HR\Enums\WarningCriterion;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeWarning;
use App\Modules\HR\Models\WarningType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * أنواع الإنذارات (evaluation design §11.7, P9): HR's list, each type tied to
 * one criterion. Since the dashboard's form has the list, a new warning must
 * take a type from it (plan F1); older free text stays until HR classifies it.
 */
class WarningTypeTest extends TestCase
{
    use RefreshDatabase;

    private const MANAGE = 'hr.warning_types.manage';

    private function type(string $name = 'مخالفة سلوكية', WarningCriterion $criterion = WarningCriterion::Conduct): WarningType
    {
        return WarningType::create(['name' => $name, 'criterion' => $criterion]);
    }

    public function test_hr_manages_the_types(): void
    {
        $this->actingAsUserWithPermissions([self::MANAGE]);

        $id = $this->postJson('/api/hr/warning-types', ['name' => 'تأخر متكرر', 'criterion' => 1])
            ->assertCreated()
            ->assertJsonPath('data.criterion_label', 'الدوام')
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->postJson('/api/hr/warning-types', ['name' => 'تأخر متكرر', 'criterion' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'يوجد نوع إنذار بهذا الاسم.']);
        $this->postJson('/api/hr/warning-types', ['name' => 'آخر', 'criterion' => 9])
            ->assertUnprocessable()->assertJsonValidationErrors('criterion');

        $this->patchJson("/api/hr/warning-types/{$id}", ['name' => 'تأخر'])->assertOk()->assertJsonPath('data.name', 'تأخر');
        // Its own name is no conflict.
        $this->patchJson("/api/hr/warning-types/{$id}", ['name' => 'تأخر'])->assertOk();

        $this->actingAsUserWithPermissions(['hr.warnings.view']);
        $this->getJson('/api/hr/warning-types')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/hr/warning-types', ['name' => 'س', 'criterion' => 1])->assertForbidden();
        $this->patchJson("/api/hr/warning-types/{$id}", ['name' => 'س'])->assertForbidden();
        $this->deleteJson("/api/hr/warning-types/{$id}")->assertForbidden();
    }

    public function test_the_list_narrows_to_the_active(): void
    {
        $this->actingAsRolelessUser();
        $this->type('أ');
        $this->type('ب')->update(['is_active' => false]);

        $this->getJson('/api/hr/warning-types')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/hr/warning-types?active=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'أ');
    }

    public function test_a_warning_takes_a_type_and_keeps_its_name(): void
    {
        $this->actingAsAdmin();
        $employee = Employee::factory()->create();
        $type = $this->type();

        $this->postJson("/api/hr/employees/{$employee->id}/warnings", ['warning_type_id' => $type->id, 'issued_on' => '2026-04-01'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'مخالفة سلوكية')
            ->assertJsonPath('data.warning_type.criterion', 2);

        $type->update(['name' => 'سلوك']);

        $this->getJson("/api/hr/employees/{$employee->id}/warnings")->assertOk()
            ->assertJsonPath('data.0.type', 'مخالفة سلوكية')
            ->assertJsonPath('data.0.warning_type.name', 'سلوك')
            ->assertJsonPath('data.0.warning_type.criterion_label', 'السلوك');
    }

    public function test_a_new_warning_must_take_a_type_from_the_list(): void
    {
        $this->actingAsAdmin();
        $employee = Employee::factory()->create();
        $type = $this->type();

        $this->postJson("/api/hr/employees/{$employee->id}/warnings", ['issued_on' => '2026-04-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['warning_type_id' => 'نوع الإنذار مطلوب.']);
        $this->postJson("/api/hr/employees/{$employee->id}/warnings", ['type' => 'تأخر', 'issued_on' => '2026-04-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['type' => 'يُختار نوع الإنذار من القائمة.']);
        $this->postJson("/api/hr/employees/{$employee->id}/warnings", ['warning_type_id' => $type->id, 'type' => 'نص', 'issued_on' => '2026-04-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->assertSame(0, EmployeeWarning::query()->count());
    }

    public function test_an_old_unclassified_warning_is_still_edited_without_a_type(): void
    {
        $this->actingAsAdmin();
        $old = EmployeeWarning::create(['employee_id' => Employee::factory()->create()->id, 'type' => 'نص قديم', 'issued_on' => '2026-04-01']);

        $this->patchJson("/api/hr/warnings/{$old->id}", ['notes' => 'تصحيح'])->assertOk()
            ->assertJsonPath('data.warning_type', null)
            ->assertJsonPath('data.type', 'نص قديم')
            ->assertJsonPath('data.notes', 'تصحيح');
    }

    public function test_an_old_warning_is_classified_and_keeps_its_text(): void
    {
        $this->actingAsAdmin();
        $warning = EmployeeWarning::create(['employee_id' => Employee::factory()->create()->id, 'type' => 'قديم', 'issued_on' => '2026-04-01']);
        $type = $this->type();

        $this->patchJson("/api/hr/warnings/{$warning->id}", ['warning_type_id' => $type->id])->assertOk()
            ->assertJsonPath('data.type', 'قديم')
            ->assertJsonPath('data.warning_type.id', $type->id);
    }

    /** Its text came from the list, so correcting the type corrects it too. */
    public function test_correcting_the_type_corrects_the_text(): void
    {
        $this->actingAsAdmin();
        $employee = Employee::factory()->create();
        [$wrong, $right] = [$this->type('تأخر', WarningCriterion::Attendance), $this->type('مخالفة سلوكية')];
        $id = $this->postJson("/api/hr/employees/{$employee->id}/warnings", ['warning_type_id' => $wrong->id, 'issued_on' => '2026-04-01'])->json('data.id');

        // The same type again changes nothing, even once HR has renamed it.
        $wrong->update(['name' => 'تأخر متكرر']);
        $this->patchJson("/api/hr/warnings/{$id}", ['warning_type_id' => $wrong->id, 'notes' => 'س'])->assertOk()->assertJsonPath('data.type', 'تأخر');

        $this->patchJson("/api/hr/warnings/{$id}", ['warning_type_id' => $right->id])->assertOk()->assertJsonPath('data.type', 'مخالفة سلوكية');
    }

    public function test_a_used_type_is_deactivated_not_deleted(): void
    {
        $this->actingAsAdmin();
        $employee = Employee::factory()->create();
        [$unused, $used] = [$this->type('أ'), $this->type('ب')];
        $warning = EmployeeWarning::create(['employee_id' => $employee->id, 'type' => 'ب', 'warning_type_id' => $used->id, 'issued_on' => '2026-04-01']);

        $this->deleteJson("/api/hr/warning-types/{$unused->id}")->assertOk();
        $this->assertSoftDeleted($unused);
        $this->deleteJson("/api/hr/warning-types/{$used->id}")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertNotSoftDeleted($used);

        $this->postJson("/api/hr/employees/{$employee->id}/warnings", ['warning_type_id' => $used->id, 'issued_on' => '2026-04-02'])
            ->assertUnprocessable()->assertJsonValidationErrors(['warning_type_id' => 'نوع الإنذار موقوف.']);
        $this->patchJson("/api/hr/warnings/{$warning->id}", ['warning_type_id' => $used->id, 'notes' => 'ملاحظة'])
            ->assertOk()->assertJsonPath('data.notes', 'ملاحظة');
    }
}
