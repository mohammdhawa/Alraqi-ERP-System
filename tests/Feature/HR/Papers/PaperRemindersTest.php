<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Services\PaperReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The employee file's morning (employee file design §5 rule 5, §7). */
class PaperRemindersTest extends TestCase
{
    use PaperFixtures;
    use RefreshDatabase;

    private Employee $employee;

    private User $account;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = Employee::factory()->create();
        $this->account = User::factory()->create(['employee_id' => $this->employee->id, 'must_change_password' => false]);
    }

    /** @return array{expiring: int, expired: int, hr: int, files_deleted: int} the morning this many days from today */
    private function morning(int $day = 0): array
    {
        return app(PaperReminders::class)->run($this->day($day));
    }

    /** @return list<array{0: string, 1: string}> type and body, in order */
    private function told(User $user): array
    {
        return DB::table('notifications')->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (object $row): array => [$row->type, $row->body])->all();
    }

    private function passport(array $with = []): EmployeeDocument
    {
        return $this->paper($this->employee, EmployeeDocumentType::Passport, ['expires_at' => $this->day(), ...$with]);
    }

    public function test_each_reminder_goes_once(): void
    {
        $this->passport();

        $sent = array_map(fn (int $day): array => array_slice(array_values($this->morning($day)), 0, 2), [-31, -30, -29, 0, 1]);

        $this->assertSame([[0, 0], [1, 0], [0, 0], [0, 1], [0, 0]], $sent);
        $this->assertSame([
            ['paper.expiring', 'جواز السفر — تنتهي في '.$this->day().'.'],
            ['paper.expired', 'جواز السفر — تاريخ انتهائها '.$this->day().'.'],
        ], $this->told($this->account));
    }

    public function test_a_missed_morning_is_made_up(): void
    {
        $this->passport();
        $this->paper($this->employee, EmployeeDocumentType::Cv, ['expires_at' => $this->day(-29)]);

        $this->morning(-27); // the passport has 27 days left; the CV 2 days past

        $this->assertSame(['paper.expiring', 'paper.expired'], array_column($this->told($this->account), 0));
    }

    public function test_a_new_expiry_date_starts_again(): void
    {
        $paper = $this->paper($this->employee, EmployeeDocumentType::Cv, ['expires_at' => $this->day()]);
        $this->morning();
        $this->papersUser();
        $url = "/api/hr/employees/{$this->employee->id}/filed-documents/{$paper->id}";

        $this->patchJson($url, ['issuer' => 'جهة'])->assertOk();
        $this->assertSame(0, $this->morning()['expired']);
        $this->patchJson($url, ['expires_at' => $this->day(10)])->assertOk();
        $this->assertSame(1, $this->morning()['expiring']);
    }

    public function test_who_is_not_reminded(): void
    {
        $current = $this->passport(['expires_at' => null]);
        $this->passport(['replaced_by_id' => $current->id]);
        $this->paper($this->employee, EmployeeDocumentType::Other, ['expires_at' => $this->day()])->delete();
        $left = Employee::factory()->create(['status' => EmployeeStatus::Terminated]);
        $this->paper($left, EmployeeDocumentType::Cv, ['expires_at' => $this->day()]);
        $hr = $this->papersUser(['hr.employees.viewIdentity']);

        $this->assertSame(['expiring' => 0, 'expired' => 0, 'hr' => 0, 'files_deleted' => 0], $this->morning());

        // Nor are they in the count, on a morning with something to tell.
        $this->paper($this->employee, EmployeeDocumentType::Cv, ['expires_at' => $this->day(-1)]);
        $this->morning();
        $this->assertSame([['papers.expiring', 'تقترب من الانتهاء: 0. انتهت: 1.']], $this->told($hr));
    }

    public function test_hr_counts_only_what_they_read(): void
    {
        [$a, $b] = [$this->unit('إدارة أ'), $this->unit('إدارة ب')];
        $this->employee->update(['department_id' => $a->id]);
        $this->passport(['expires_at' => $this->day(5)]);
        $this->paper($this->employee, EmployeeDocumentType::Cv, ['expires_at' => $this->day(-1)]);
        $full = $this->papersUser(['hr.employees.viewIdentity']);
        $noIdentity = $this->papersUser();
        $ofB = $this->papersUser(['hr.employees.viewIdentity'], ScopeType::Unit, $b->id);

        $this->assertSame(2, $this->morning()['hr']);

        $this->assertSame([['papers.expiring', 'تقترب من الانتهاء: 1. انتهت: 1.']], $this->told($full));
        $this->assertSame([['papers.expiring', 'تقترب من الانتهاء: 0. انتهت: 1.']], $this->told($noIdentity));
        $this->assertSame([], $this->told($ofB));

        // The next morning nothing is new, though both still stand.
        $this->assertSame(0, $this->morning()['hr']);

        // Something new that only one of them reads is told to that one, with all that stands.
        $this->paper($this->employee, EmployeeDocumentType::IdFront, ['expires_at' => $this->day(6)]);
        $this->assertSame(1, $this->morning()['hr']);
        $this->assertSame('تقترب من الانتهاء: 2. انتهت: 1.', $this->told($full)[1][1]);
    }

    public function test_hr_is_told_what_waits(): void
    {
        $hr = $this->papersUser();
        $administrator = $this->actingAsAdmin();
        $inactive = $this->papersUser();
        $inactive->update(['is_active' => false]);
        $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->uploadOf($this->employee, EmployeeDocumentType::Other);
        $this->uploadOf($this->employee, EmployeeDocumentType::Passport); // not theirs to read
        $this->uploadOf($hr->employee, EmployeeDocumentType::Cv);         // their own

        $this->morning();

        $this->assertSame([['papers.waiting', 'العدد: 2.']], $this->told($hr));
        $this->assertSame([], $this->told($administrator)); // a bypass is not a grant
        $this->assertSame([], $this->told($inactive));
    }

    public function test_the_reminder_leaves_no_audit_row(): void
    {
        $paper = $this->passport();
        $updated = $paper->fresh()->updated_at;
        $rows = fn (): int => DB::table('audit_logs')->where('auditable_type', 'employee_document')->count();
        $before = $rows();

        $this->travel(1)->hours();
        app(PaperReminders::class)->run($paper->expires_at->toDateString());

        $this->assertNotNull($paper->fresh()->expiry_notified_at);
        $this->assertSame($before, $rows());
        $this->assertEquals($updated, $paper->fresh()->updated_at);
    }

    public function test_only_a_rejected_uploads_file_is_deleted(): void
    {
        $upload = fn (PaperUploadStatus $status, int $daysAgo, array $with = []) => $this->uploadOf($this->employee, EmployeeDocumentType::Cv, [
            'status' => $status, 'decided_at' => now()->subDays($daysAgo), 'rejection_reason' => 'غير واضحة', ...$with,
        ]);
        $old = $upload(PaperUploadStatus::Rejected, 30);
        $recorded = $upload(PaperUploadStatus::Rejected, 40);
        $this->paper($this->employee, EmployeeDocumentType::Cv, ['file_path' => $recorded->file_path])->delete(); // a removed paper keeps its file
        $kept = [$recorded, $upload(PaperUploadStatus::Rejected, 29), $upload(PaperUploadStatus::Accepted, 60), $upload(PaperUploadStatus::Waiting, 60)];

        $this->assertSame(1, $this->morning()['files_deleted']);

        Storage::disk('local')->assertMissing($old->file_path);
        $this->assertSame([null, 'غير واضحة'], [$old->fresh()->file_path, $old->fresh()->rejection_reason]);
        foreach ($kept as $other) {
            Storage::disk('local')->assertExists($other->file_path);
            $this->assertSame($other->file_path, $other->fresh()->file_path);
        }
    }

    public function test_the_command_runs_the_morning(): void
    {
        $this->passport();

        $this->artisan('hr:papers-daily')->expectsOutputToContain('expired: 1')->assertSuccessful();
        $this->artisan('schedule:list')->expectsOutputToContain('hr:papers-daily');
    }
}
