<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Modules\Announcements\Enums\AnnouncementAudience;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Announcements\Services\AnnouncementSending;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Shared\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Deleting an announcement (documents design §12): its sender or the system
 * administrator soft-deletes it. It leaves every list, and its recipients and
 * files are kept for the trail.
 */
class DeleteAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private User $hrManager;

    private User $admin;

    private User $employee;

    private Department $hr;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seedRbac();

        $root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->hr = Department::create([
            'name' => 'إدارة الموارد البشرية', 'code' => config('leave.hr_unit_code'),
            'level' => 2, 'parent_id' => $root->id, 'sector' => 1,
        ]);

        $this->hrManager = $this->person($this->hr);
        $this->hr->update(['manager_id' => $this->hrManager->employee_id]);
        $this->employee = $this->person($root);

        $this->admin = User::factory()->create(['must_change_password' => false]);
        $this->admin->roles()->attach(Role::query()->where('name', User::SUPER_ADMIN_ROLE)->value('id'));
    }

    private function person(Department $unit): User
    {
        return User::factory()->create([
            'employee_id'          => Employee::factory()->create(['department_id' => $unit->id])->id,
            'must_change_password' => false,
        ]);
    }

    private function announce(User $sender): Announcement
    {
        return app(AnnouncementSending::class)->send($sender, [
            'title'       => 'إعلان',
            'body'        => 'نص',
            'audience'    => AnnouncementAudience::All,
            'unit_id'     => null,
            'attachments' => [UploadedFile::fake()->create('f.pdf', 10, 'application/pdf')],
        ]);
    }

    private function remove(User $as, Announcement $announcement): TestResponse
    {
        Sanctum::actingAs($as);

        return $this->deleteJson("/api/announcements/{$announcement->id}");
    }

    public function test_the_sender_deletes(): void
    {
        $announcement = $this->announce($this->hrManager);

        Sanctum::actingAs($this->hrManager);
        $this->getJson("/api/announcements/{$announcement->id}")->assertJsonPath('data.can.delete', true);

        $this->remove($this->hrManager, $announcement)
            ->assertOk()
            ->assertJsonPath('message', 'تم حذف الإعلان.');

        $deleted = Announcement::withTrashed()->findOrFail($announcement->id);
        $this->assertTrue($deleted->trashed());
        $this->assertSame($this->hrManager->id, $deleted->deleted_by);

        // Kept for the trail.
        $this->assertSame(1, DB::table('announcement_recipients')->where('announcement_id', $announcement->id)->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertTrue(AuditLog::query()
            ->where('auditable_type', 'announcement')
            ->where('auditable_id', $announcement->id)
            ->where('event', 'deleted')
            ->exists());

        // A second delete: it is gone.
        $this->remove($this->hrManager, $announcement)->assertStatus(410);
    }

    public function test_the_administrator_deletes_anyones(): void
    {
        $announcement = $this->announce($this->hrManager);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/announcements/{$announcement->id}")->assertJsonPath('data.can.delete', true);

        $this->remove($this->admin, $announcement)->assertOk();
        $this->assertSame($this->admin->id, Announcement::withTrashed()->findOrFail($announcement->id)->deleted_by);
    }

    public function test_another_sender_may_not_delete(): void
    {
        $byAdmin = $this->announce($this->admin);

        $this->remove($this->hrManager, $byAdmin)->assertForbidden();
        $this->remove($this->employee, $byAdmin)
            ->assertForbidden()
            ->assertJsonPath('message', 'لا يرسل الإعلانات إلا مدير النظام ومدير الموارد البشرية.');

        // A recipient sees no delete right either.
        Sanctum::actingAs($this->employee);
        $this->getJson("/api/me/announcements/{$byAdmin->id}")->assertJsonPath('data.can.delete', false);

        $this->assertFalse($byAdmin->fresh()->trashed());
    }

    public function test_a_deleted_one_leaves_every_list(): void
    {
        $kept = $this->announce($this->hrManager);
        $gone = $this->announce($this->hrManager);

        $this->remove($this->hrManager, $gone)->assertOk();

        foreach ([[$this->hrManager, '/api/announcements'], [$this->admin, '/api/announcements'], [$this->employee, '/api/me/announcements']] as [$user, $uri]) {
            Sanctum::actingAs($user);
            $this->getJson($uri)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $kept->id);
        }
    }
}
