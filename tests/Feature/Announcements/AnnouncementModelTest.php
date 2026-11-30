<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Modules\Announcements\Enums\AnnouncementAudience;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Resources\AuditTargetStub;
use App\Modules\Departments\Models\Department;
use App\Shared\Models\AuditLog;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The announcements tables (documents design §12): what an announcement
 * keeps, who received it and when they read it.
 */
class AnnouncementModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_announcement_is_audited_under_its_alias(): void
    {
        $sender = User::factory()->create(['must_change_password' => false]);
        $unit = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);

        $announcement = Announcement::create([
            'sender_id'        => $sender->id,
            'title'            => 'إعلان عام',
            'body'             => "السطر الأول\nالسطر الثاني",
            'audience'         => AnnouncementAudience::Unit,
            'unit_id'          => $unit->id,
            'recipients_count' => 0,
        ]);

        $this->assertSame('announcement', $announcement->getMorphClass());
        $this->assertSame(Announcement::class, Relation::getMorphedModel('announcement'));
        $this->assertSame('إعلان', AuditTargetStub::TYPE_LABELS['announcement']);
        $this->assertTrue(AuditLog::query()
            ->where('auditable_type', 'announcement')
            ->where('auditable_id', $announcement->id)
            ->where('event', 'created')
            ->exists());

        $fresh = $announcement->fresh();
        $this->assertSame(AnnouncementAudience::Unit, $fresh->audience);
        $this->assertSame('وحدة', $fresh->audience->label());
        $this->assertSame("السطر الأول\nالسطر الثاني", $fresh->body);
        $this->assertTrue($fresh->sender->is($sender));
        $this->assertTrue($fresh->unit->is($unit));
        $this->assertSame('الجميع', AnnouncementAudience::All->label());
        $this->assertSame('المدراء', AnnouncementAudience::Managers->label());
    }

    public function test_the_recipients_relation_reads_read_at(): void
    {
        $sender = User::factory()->create(['must_change_password' => false]);
        [$first, $second] = User::factory()->count(2)->create(['must_change_password' => false]);

        $announcement = Announcement::create([
            'sender_id'        => $sender->id,
            'title'            => 'إعلان',
            'body'             => 'نص',
            'audience'         => AnnouncementAudience::All,
            'recipients_count' => 2,
        ]);

        DB::table('announcement_recipients')->insert([
            ['announcement_id' => $announcement->id, 'user_id' => $first->id, 'read_at' => '2026-11-28 09:00:00'],
            ['announcement_id' => $announcement->id, 'user_id' => $second->id, 'read_at' => null],
        ]);

        $recipients = $announcement->recipients()->orderBy('users.id')->get();

        $this->assertSame([$first->id, $second->id], $recipients->pluck('id')->all());
        $this->assertSame('2026-11-28 09:00:00', $recipients[0]->pivot->read_at->format('Y-m-d H:i:s'));
        $this->assertNull($recipients[1]->pivot->read_at);
    }
}
