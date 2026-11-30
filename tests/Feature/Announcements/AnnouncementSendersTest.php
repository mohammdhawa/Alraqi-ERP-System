<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Modules\Announcements\Services\AnnouncementSenders;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Who sends an announcement (D26.1): the system administrator and the HR
 * manager — the manager of the HR unit itself, not of a unit under it.
 */
class AnnouncementSendersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{root: Department, hr: Department, hrSection: Department}
     */
    private function chart(): array
    {
        $root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $hr = Department::create([
            'name'      => 'إدارة الموارد البشرية',
            'code'      => config('leave.hr_unit_code'),
            'level'     => 2,
            'parent_id' => $root->id,
            'sector'    => 1,
        ]);
        $hrSection = Department::create(['name' => 'قسم التوظيف', 'level' => 3, 'parent_id' => $hr->id]);

        foreach ([$root, $hr, $hrSection] as $unit) {
            $unit->update(['manager_id' => Employee::factory()->create()->id]);
        }

        return compact('root', 'hr', 'hrSection');
    }

    private function accountOf(?Employee $employee): User
    {
        return User::factory()->create(['employee_id' => $employee?->id, 'must_change_password' => false]);
    }

    public function test_the_hr_manager_sends(): void
    {
        $chart = $this->chart();
        $user = $this->accountOf($chart['hr']->manager);

        $this->assertTrue((new AnnouncementSenders)->canSend($user));
        $this->assertTrue(Gate::forUser($user)->allows('announcements.send'));
    }

    public function test_a_manager_under_hr_does_not_send(): void
    {
        $chart = $this->chart();
        $user = $this->accountOf($chart['hrSection']->manager);

        $this->assertFalse((new AnnouncementSenders)->canSend($user));
        $this->assertFalse(Gate::forUser($user)->allows('announcements.send'));
        $this->assertFalse(Gate::forUser($this->accountOf($chart['root']->manager))->allows('announcements.send'));
    }

    public function test_a_plain_employee_does_not_send(): void
    {
        $this->chart();

        $this->assertFalse(Gate::forUser($this->accountOf(Employee::factory()->create()))->allows('announcements.send'));
        $this->assertFalse(Gate::forUser($this->accountOf(null))->allows('announcements.send'));
    }

    public function test_the_system_administrator_sends(): void
    {
        $this->chart();
        $this->seedRbac();
        $admin = $this->accountOf(null);
        $admin->roles()->attach(Role::query()->where('name', User::SUPER_ADMIN_ROLE)->value('id'));

        $this->assertFalse((new AnnouncementSenders)->canSend($admin));
        $this->assertTrue(Gate::forUser($admin)->allows('announcements.send'));
    }

    public function test_the_hr_manager_of_an_inactive_hr_unit_does_not_send(): void
    {
        $chart = $this->chart();
        $user = $this->accountOf($chart['hr']->manager);

        $chart['hr']->update(['is_active' => false]);

        $this->assertFalse(Gate::forUser($user)->allows('announcements.send'));
    }
}
