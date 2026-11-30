<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Modules\Announcements\Enums\AnnouncementAudience;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Announcements\Resources\AnnouncementResource;
use App\Modules\Announcements\Services\AnnouncementSending;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reading announcements (documents design §12): a recipient lists and opens
 * what they received, and only that; a deleted one answers 410 to them. The
 * sender sees what they sent; the system administrator sees everything.
 */
class ReadAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private const GONE = 'حُذف هذا الإعلان.';

    private User $hrManager;

    private User $admin;

    private User $accountant;

    private User $engineer;

    private Department $finance;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seedRbac();

        $root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $hr = Department::create([
            'name' => 'إدارة الموارد البشرية', 'code' => config('leave.hr_unit_code'),
            'level' => 2, 'parent_id' => $root->id, 'sector' => 1,
        ]);
        $this->finance = Department::create(['name' => 'إدارة المالية', 'level' => 2, 'parent_id' => $root->id, 'sector' => 1]);
        $engineering = Department::create(['name' => 'الإدارة الهندسية', 'level' => 2, 'parent_id' => $root->id, 'sector' => 1]);

        $this->hrManager = $this->person($hr);
        $hr->update(['manager_id' => $this->hrManager->employee_id]);
        $this->accountant = $this->person($this->finance);
        $this->engineer = $this->person($engineering);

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

    private function announce(User $sender, string $title, ?Department $unit = null, int $files = 1): Announcement
    {
        return app(AnnouncementSending::class)->send($sender, [
            'title'       => $title,
            'body'        => 'نص الإعلان',
            'audience'    => $unit === null ? AnnouncementAudience::All : AnnouncementAudience::Unit,
            'unit_id'     => $unit?->id,
            'attachments' => array_map(static fn (int $i): UploadedFile => UploadedFile::fake()->create("f{$i}.pdf", 10, 'application/pdf'), range(1, $files)),
        ]);
    }

    private function as(User $user, string $uri): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->getJson($uri);
    }

    private function readAt(Announcement $announcement, User $user): ?string
    {
        $value = DB::table('announcement_recipients')
            ->where('announcement_id', $announcement->id)
            ->where('user_id', $user->id)
            ->value('read_at');

        return $value === null ? null : (string) $value;
    }

    public function test_a_recipient_lists_and_opens_an_announcement(): void
    {
        $first = $this->announce($this->hrManager, 'الأول');
        $second = $this->announce($this->admin, 'الثاني');
        $this->announce($this->hrManager, 'للهندسة فقط', $this->engineer->employee->department);

        $this->as($this->accountant, '/api/me/announcements')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.1.id', $first->id)
            ->assertJsonPath('data.1.title', 'الأول')
            ->assertJsonPath('data.1.can.delete', false)
            ->assertJsonPath('meta.total', 2);

        Carbon::setTestNow('2026-11-28 09:00:00');
        $this->as($this->accountant, "/api/me/announcements/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.title', 'الأول')
            ->assertJsonPath('data.body', 'نص الإعلان')
            ->assertJsonPath('data.read_at', '2026-11-28T09:00:00+03:00');
        $this->assertSame('2026-11-28 09:00:00', $this->readAt($first, $this->accountant));

        Carbon::setTestNow('2026-11-29 10:00:00');
        $this->as($this->accountant, "/api/me/announcements/{$first->id}")->assertOk();
        $this->assertSame('2026-11-28 09:00:00', $this->readAt($first, $this->accountant), 'the first open is kept');
        $this->assertNull($this->readAt($first, $this->engineer));

        $attachment = $first->attachments()->firstOrFail();
        $this->as($this->accountant, "/api/me/announcements/{$first->id}/attachments/{$attachment->id}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->as($this->accountant, '/api/me/announcements')->assertJsonPath('data.1.read_at', '2026-11-28T09:00:00+03:00');
    }

    public function test_a_non_recipient_gets_not_found(): void
    {
        $forEngineers = $this->announce($this->hrManager, 'للهندسة فقط', $this->engineer->employee->department);
        $attachment = $forEngineers->attachments()->firstOrFail();

        foreach ([$this->accountant, $this->hrManager, $this->admin] as $outsider) {
            $this->as($outsider, "/api/me/announcements/{$forEngineers->id}")->assertNotFound();
            $this->as($outsider, "/api/me/announcements/{$forEngineers->id}/attachments/{$attachment->id}")->assertNotFound();
        }

        $this->as($this->accountant, '/api/me/announcements/999999')->assertNotFound();
        $this->as($this->accountant, '/api/me/announcements')->assertJsonCount(0, 'data');
    }

    public function test_an_attachment_of_another_announcement_is_not_found(): void
    {
        $mine = $this->announce($this->hrManager, 'الأول');
        $other = $this->announce($this->hrManager, 'الثاني');
        $foreign = $other->attachments()->firstOrFail();

        $this->as($this->accountant, "/api/me/announcements/{$mine->id}/attachments/{$foreign->id}")->assertNotFound();
        $this->as($this->hrManager, "/api/announcements/{$mine->id}/attachments/{$foreign->id}")->assertNotFound();
    }

    public function test_a_deleted_announcement_answers_gone_to_its_recipient(): void
    {
        $announcement = $this->announce($this->hrManager, 'الأول', $this->finance);
        $attachment = $announcement->attachments()->firstOrFail();
        $announcement->update(['deleted_by' => $this->hrManager->id]);
        $announcement->delete();

        $this->as($this->accountant, "/api/me/announcements/{$announcement->id}")
            ->assertStatus(410)
            ->assertJsonPath('message', self::GONE);
        $this->as($this->accountant, "/api/me/announcements/{$announcement->id}/attachments/{$attachment->id}")
            ->assertStatus(410);
        $this->assertNull($this->readAt($announcement, $this->accountant));

        // Not a recipient: still nothing to know.
        $this->as($this->engineer, "/api/me/announcements/{$announcement->id}")->assertNotFound();

        $this->as($this->hrManager, "/api/announcements/{$announcement->id}")
            ->assertStatus(410)
            ->assertJsonPath('message', self::GONE);
    }

    public function test_the_sender_sees_what_they_sent_with_counts(): void
    {
        $toAll = $this->announce($this->hrManager, 'للجميع', files: 2);
        $toFinance = $this->announce($this->hrManager, 'للمالية', $this->finance);
        $this->announce($this->admin, 'من مدير النظام');

        $this->as($this->hrManager, '/api/announcements')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $toFinance->id)
            ->assertJsonPath('data.0.recipients_count', 1)
            ->assertJsonPath('data.0.unit.name', 'إدارة المالية')
            ->assertJsonPath('data.0.can.delete', true)
            ->assertJsonPath('data.1.id', $toAll->id)
            ->assertJsonPath('data.1.recipients_count', 2)
            ->assertJsonCount(2, 'data.1.attachments');

        $this->as($this->hrManager, "/api/announcements/{$toAll->id}")
            ->assertOk()
            ->assertJsonPath('data.recipients_count', 2);

        $attachment = $toAll->attachments()->firstOrFail();
        $this->as($this->hrManager, "/api/announcements/{$toAll->id}/attachments/{$attachment->id}")->assertOk();

        // Not a sender at all: the sender's words.
        $this->as($this->accountant, '/api/announcements')
            ->assertForbidden()
            ->assertJsonPath('message', 'لا يرسل الإعلانات إلا مدير النظام ومدير الموارد البشرية.');
        $this->as($this->accountant, "/api/announcements/{$toAll->id}")->assertForbidden();
    }

    public function test_the_administrator_sees_every_announcement(): void
    {
        $this->announce($this->hrManager, 'الأول');
        $this->announce($this->admin, 'الثاني');

        $this->as($this->admin, '/api/announcements?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'الثاني')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_an_announcement_outlives_its_senders_deleted_account(): void
    {
        $announcement = $this->announce($this->hrManager, 'الأول');
        $this->hrManager->delete();

        $this->as($this->accountant, '/api/me/announcements')
            ->assertOk()
            ->assertJsonPath('data.0.sender.id', $this->hrManager->id);
        $this->as($this->accountant, "/api/me/announcements/{$announcement->id}")->assertOk();
        $this->as($this->admin, '/api/announcements')
            ->assertOk()
            ->assertJsonPath('data.0.id', $announcement->id);
    }

    public function test_a_deleted_attachment_is_not_found(): void
    {
        $announcement = $this->announce($this->hrManager, 'الأول');
        $attachment = $announcement->attachments()->firstOrFail();
        $attachment->delete();

        $this->as($this->accountant, "/api/me/announcements/{$announcement->id}/attachments/{$attachment->id}")->assertNotFound();
        $this->as($this->hrManager, "/api/announcements/{$announcement->id}/attachments/{$attachment->id}")->assertNotFound();
    }

    public function test_a_former_hr_manager_is_not_offered_the_delete(): void
    {
        $announcement = $this->announce($this->hrManager, 'الأول')->load(AnnouncementResource::RELATIONS);
        $this->hrManager->employee->department->update(['manager_id' => $this->accountant->employee_id]);

        $canDelete = function (User $user) use ($announcement): bool {
            $request = Request::create('/');
            $request->setUserResolver(static fn (): User => $user);

            return AnnouncementResource::make($announcement)->resolve($request)['can']['delete'];
        };

        $this->assertFalse($canDelete($this->hrManager->fresh()), 'no longer a sender');
        $this->assertFalse($canDelete($this->accountant->fresh()), 'the new HR manager did not send it');
        $this->assertTrue($canDelete($this->admin));
    }

    public function test_a_sender_does_not_see_another_senders_announcement(): void
    {
        $byAdmin = $this->announce($this->admin, 'من مدير النظام');
        $attachment = $byAdmin->attachments()->firstOrFail();

        $this->as($this->hrManager, "/api/announcements/{$byAdmin->id}")->assertForbidden();
        $this->as($this->hrManager, "/api/announcements/{$byAdmin->id}/attachments/{$attachment->id}")->assertForbidden();
        $this->as($this->admin, "/api/announcements/{$byAdmin->id}")->assertOk();
    }
}
