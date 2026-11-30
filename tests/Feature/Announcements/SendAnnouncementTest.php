<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Modules\Announcements\Models\Announcement;
use App\Modules\Announcements\Services\AnnouncementAudiences;
use App\Modules\Announcements\Services\AnnouncementSending;
use App\Modules\Auth\Models\Notification;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use App\Shared\Support\NotificationEventCatalogue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Sending an announcement (D26, documents design §12): the HR manager or the
 * system administrator sends a title, a text and files to every account, to
 * the managers or to a unit and everything under it. The recipients are fixed
 * at sending, each is told once, and a failure leaves nothing behind.
 */
class SendAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_A_SENDER = 'لا يرسل الإعلانات إلا مدير النظام ومدير الموارد البشرية.';

    private const ATTACHMENT = 'المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.';

    private Department $root;

    private Department $hr;

    private Department $hrSection;

    private Department $finance;

    private Department $financeSection;

    private Department $financeOffice;

    /** @var array<string, User> */
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->hr = Department::create([
            'name' => 'إدارة الموارد البشرية', 'code' => config('leave.hr_unit_code'),
            'level' => 2, 'parent_id' => $this->root->id, 'sector' => 1,
        ]);
        $this->hrSection = Department::create(['name' => 'قسم التوظيف', 'level' => 3, 'parent_id' => $this->hr->id]);
        $this->finance = Department::create(['name' => 'إدارة المالية', 'level' => 2, 'parent_id' => $this->root->id, 'sector' => 1]);
        $this->financeSection = Department::create(['name' => 'قسم الحسابات', 'level' => 3, 'parent_id' => $this->finance->id]);
        $this->financeOffice = Department::create(['name' => 'مكتب الرواتب', 'level' => 4, 'parent_id' => $this->financeSection->id]);

        $this->accounts['gm'] = $this->managerOf($this->root);
        $this->accounts['hr'] = $this->managerOf($this->hr);
        $this->accounts['hrSection'] = $this->managerOf($this->hrSection);
        $this->accounts['finance'] = $this->managerOf($this->finance);
        $this->accounts['financeSection'] = $this->managerOf($this->financeSection);
        $this->accounts['financeOffice'] = $this->managerOf($this->financeOffice);

        $this->accounts['hrClerk'] = $this->person($this->hrSection);
        $this->accounts['accountant'] = $this->person($this->financeSection);
        $this->accounts['payroll'] = $this->person($this->financeOffice);
    }

    private function person(Department $unit, bool $active = true): User
    {
        $employee = Employee::factory()->create(['department_id' => $unit->id]);

        return User::factory()->create([
            'employee_id' => $employee->id, 'is_active' => $active, 'must_change_password' => false,
        ]);
    }

    private function managerOf(Department $unit): User
    {
        $user = $this->person($unit);
        $unit->update(['manager_id' => $user->employee_id]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function send(array $overrides = [], string $as = 'hr'): TestResponse
    {
        Sanctum::actingAs($this->accounts[$as]);

        return $this->post('/api/announcements', $overrides + [
            'title'    => 'اجتماع عام',
            'body'     => 'يعقد اجتماع عام يوم الخميس.',
            'audience' => 1,
        ], ['Accept' => 'application/json']);
    }

    /** @return array<int, int> */
    private function recipientsOf(int $announcementId): array
    {
        return DB::table('announcement_recipients')
            ->where('announcement_id', $announcementId)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /** @param  array<int, string>  $names */
    private function ids(array $names): array
    {
        $ids = array_map(fn (string $name): int => (int) $this->accounts[$name]->id, $names);
        sort($ids);

        return $ids;
    }

    private function assertNothingWasSent(): void
    {
        $this->assertSame(0, Announcement::withTrashed()->count());
        $this->assertSame(0, DB::table('announcement_recipients')->count());
        $this->assertSame(0, Notification::query()->count());
        $this->assertSame(0, Attachment::withTrashed()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_hr_manager_sends_to_everyone(): void
    {
        // Not reached: an inactive account, a deleted employee's account and
        // an account with no employee.
        $this->person($this->finance, active: false);
        $gone = $this->person($this->finance);
        $gone->employee->delete();
        User::factory()->create(['must_change_password' => false]);

        $body = trim(str_repeat('نص طويل ', 40));

        $response = $this->send(['body' => $body])
            ->assertCreated()
            ->assertJsonPath('message', 'تم إرسال الإعلان.')
            ->assertJsonPath('data.title', 'اجتماع عام')
            ->assertJsonPath('data.body', $body)
            ->assertJsonPath('data.audience.value', 1)
            ->assertJsonPath('data.audience.label', 'الجميع')
            ->assertJsonPath('data.unit', null)
            ->assertJsonPath('data.sender.id', $this->accounts['hr']->id)
            ->assertJsonPath('data.recipients_count', 8)
            ->assertJsonPath('data.attachments', []);

        $id = (int) $response->json('data.id');
        $everyoneButTheSender = $this->ids(['gm', 'hrSection', 'finance', 'financeSection', 'financeOffice', 'hrClerk', 'accountant', 'payroll']);

        $this->assertSame($everyoneButTheSender, $this->recipientsOf($id));
        $this->assertSame(8, Announcement::query()->findOrFail($id)->recipients_count);

        $notifications = Notification::query()->orderBy('user_id')->get();
        $this->assertSame($everyoneButTheSender, $notifications->pluck('user_id')->map(static fn ($id): int => (int) $id)->all());

        foreach ($notifications as $notification) {
            $this->assertSame('اجتماع عام', $notification->title);
            $this->assertSame(Str::limit($body, 200), $notification->body);
            $this->assertSame(NotificationEventCatalogue::ANNOUNCEMENT_SENT, $notification->type);
            $this->assertSame('announcement', $notification->reference_type);
            $this->assertSame($id, (int) $notification->reference_id);
        }

        $this->assertSame('announcement.sent', NotificationEventCatalogue::ANNOUNCEMENT_SENT);
        $this->assertSame('إعلان', NotificationEventCatalogue::labelOf('announcement.sent'));
    }

    public function test_managers_only(): void
    {
        $this->financeSection->update(['is_active' => false]);
        $this->managerOf(Department::create(['name' => 'قسم مغلق', 'level' => 3, 'parent_id' => $this->hr->id, 'is_active' => false]));
        $inactiveAccount = $this->managerOf(Department::create(['name' => 'قسم آخر', 'level' => 3, 'parent_id' => $this->finance->id]));
        $inactiveAccount->update(['is_active' => false]);

        $id = (int) $this->send(['audience' => 2])
            ->assertCreated()
            ->assertJsonPath('data.audience.label', 'المدراء')
            ->json('data.id');

        // The sender is a manager too, and left out; the root's manager
        // counts whatever its flag.
        $this->assertSame($this->ids(['gm', 'hrSection', 'finance', 'financeOffice']), $this->recipientsOf($id));
    }

    public function test_a_unit_reaches_every_unit_under_it(): void
    {
        $this->financeSection->update(['is_active' => false]);
        $this->person($this->financeOffice, active: false);
        $gone = $this->person($this->financeOffice);
        $gone->employee->delete();

        $id = (int) $this->send(['audience' => 3, 'unit_id' => $this->finance->id])
            ->assertCreated()
            ->assertJsonPath('data.audience.value', 3)
            ->assertJsonPath('data.unit.id', $this->finance->id)
            ->assertJsonPath('data.unit.name', 'إدارة المالية')
            ->json('data.id');

        $this->assertSame(
            $this->ids(['finance', 'financeSection', 'financeOffice', 'accountant', 'payroll']),
            $this->recipientsOf($id),
        );
    }

    public function test_an_audience_of_nobody_is_refused(): void
    {
        $empty = Department::create(['name' => 'قسم جديد', 'level' => 3, 'parent_id' => $this->finance->id]);

        $this->send(['audience' => 3, 'unit_id' => $empty->id, 'attachments' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]])
            ->assertStatus(422)
            ->assertJsonPath('message', 'لا يصل هذا الإعلان إلى أحد.');

        // The sender alone is nobody too.
        $hrOnly = Department::create(['name' => 'مكتب', 'level' => 4, 'parent_id' => $this->hrSection->id]);
        $hrOnly->update(['manager_id' => null]);
        $this->send(['audience' => 3, 'unit_id' => $hrOnly->id])->assertStatus(422);

        $this->assertNothingWasSent();
    }

    public function test_ten_files_and_images_are_attached(): void
    {
        $files = [UploadedFile::fake()->image('photo.png'), UploadedFile::fake()->create('report.pdf', 100, 'application/pdf')];

        foreach (['docx', 'xlsx', 'pptx', 'txt', 'jpg', 'webp', 'gif', 'doc'] as $extension) {
            $files[] = UploadedFile::fake()->create("file.{$extension}", 20);
        }

        $response = $this->send(['attachments' => $files])->assertCreated();

        $attachments = $response->json('data.attachments');
        $this->assertCount(10, $attachments);
        $this->assertSame('photo.png', $attachments[0]['original_name']);
        $this->assertTrue($attachments[0]['is_image']);
        $this->assertSame('report.pdf', $attachments[1]['original_name']);
        $this->assertFalse($attachments[1]['is_image']);
        $this->assertCount(10, Storage::disk('local')->allFiles());

        $files[] = UploadedFile::fake()->create('eleven.pdf', 10, 'application/pdf');
        $this->send(['attachments' => $files])
            ->assertStatus(422)
            ->assertJsonPath('errors.attachments.0', 'لا تزيد المرفقات على 10.');

        $this->send(['attachments' => [UploadedFile::fake()->create('big.pdf', 20481, 'application/pdf')]])
            ->assertStatus(422)
            ->assertJsonPath('errors', ['attachments.0' => [self::ATTACHMENT]]);

        $this->send(['attachments' => [UploadedFile::fake()->create('script.exe', 10)]])
            ->assertStatus(422)
            ->assertJsonPath('errors', ['attachments.0' => [self::ATTACHMENT]]);
    }

    public function test_the_validation_copy(): void
    {
        $cases = [
            [['title' => ''], 'title', 'عنوان الإعلان مطلوب.'],
            [['title' => str_repeat('ع', 151)], 'title', 'عنوان الإعلان لا يزيد على 150 حرفاً.'],
            [['body' => ''], 'body', 'نص الإعلان مطلوب.'],
            [['body' => str_repeat('ن', 5001)], 'body', 'نص الإعلان لا يزيد على 5000 حرف.'],
            [['audience' => ''], 'audience', 'الفئة المستهدفة مطلوبة.'],
            [['audience' => 4], 'audience', 'الفئة المستهدفة غير صالحة.'],
            [['audience' => 'all'], 'audience', 'الفئة المستهدفة غير صالحة.'],
            [['audience' => 3], 'unit_id', 'حدد الوحدة المستهدفة.'],
            [['audience' => 3, 'unit_id' => 999999], 'unit_id', 'الوحدة المحددة غير موجودة.'],
            [['audience' => 1, 'unit_id' => $this->finance->id], 'unit_id', 'لا تُحدد وحدة إلا لإعلان موجّه إلى وحدة.'],
        ];

        foreach ($cases as [$input, $field, $message]) {
            $this->send($input)->assertStatus(422)->assertJsonPath("errors.{$field}.0", $message);
        }

        $deleted = Department::create(['name' => 'قسم محذوف', 'level' => 3, 'parent_id' => $this->finance->id]);
        $deleted->delete();
        $this->send(['audience' => 3, 'unit_id' => $deleted->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.unit_id.0', 'الوحدة المحددة غير موجودة.');

        // The limits themselves are accepted.
        $this->send(['title' => str_repeat('ع', 150), 'body' => str_repeat('ن', 5000)])->assertCreated();
    }

    public function test_only_the_two_senders_may_send(): void
    {
        $this->send([], 'hrSection')->assertForbidden()->assertJsonPath('message', self::NOT_A_SENDER);
        $this->send([], 'accountant')->assertForbidden()->assertJsonPath('message', self::NOT_A_SENDER);
        $this->send([], 'gm')->assertForbidden()->assertJsonPath('message', self::NOT_A_SENDER);
        $this->assertNothingWasSent();

        $this->seedRbac();
        $admin = User::factory()->create(['must_change_password' => false]);
        $admin->roles()->attach(Role::query()->where('name', User::SUPER_ADMIN_ROLE)->value('id'));
        $this->accounts['admin'] = $admin;

        $id = (int) $this->send([], 'admin')->assertCreated()->json('data.id');

        // The administrator has no employee; every linked account is reached.
        $this->assertCount(9, $this->recipientsOf($id));
    }

    public function test_every_account_costs_no_query_each(): void
    {
        $count = function (int $accounts): int {
            DB::table('announcement_recipients')->delete();
            Notification::query()->delete();
            Announcement::withTrashed()->forceDelete();

            while (User::query()->whereNotNull('employee_id')->count() < $accounts) {
                $this->person($this->financeOffice);
            }

            // Warm the gate, the route and the guard outside the count.
            $this->send()->assertCreated();

            DB::enableQueryLog();
            DB::flushQueryLog();
            $response = $this->send()->assertCreated();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertSame($accounts - 1, $response->json('data.recipients_count'));
            $this->assertSame($accounts - 1, DB::table('announcement_recipients')->where('announcement_id', $response->json('data.id'))->count());

            return $queries;
        };

        $this->assertSame($count(30), $count(300));
    }

    public function test_large_audiences_are_written_in_chunks(): void
    {
        $this->app->bind(AnnouncementSending::class, static fn ($app): AnnouncementSending => new AnnouncementSending(
            $app->make(AnnouncementAudiences::class),
            $app->make(AttachmentStore::class),
            $app->make(NotificationService::class),
            chunk: 3,
        ));

        $inserts = ['announcement_recipients' => 0, 'notifications' => 0];
        DB::connection()->beforeExecuting(static function (string $query) use (&$inserts): void {
            foreach (array_keys($inserts) as $table) {
                if (preg_match('/^insert into [`"]?'.$table.'\b/i', $query) === 1) {
                    $inserts[$table]++;
                }
            }
        });

        $id = (int) $this->send()->assertCreated()->assertJsonPath('data.recipients_count', 8)->json('data.id');

        // Eight recipients, three to an insert: three of each, never one per person.
        $this->assertSame(['announcement_recipients' => 3, 'notifications' => 3], $inserts);
        $this->assertCount(8, $this->recipientsOf($id));
        $this->assertSame(8, Notification::query()->count());
    }

    public function test_the_audience_is_read_inside_the_sending_transaction(): void
    {
        $levels = [];
        DB::connection()->beforeExecuting(static function (string $query) use (&$levels): void {
            if (preg_match('/^select [`"]?users[`"]?\.[`"]?id[`"]? from [`"]?users\b/i', $query) === 1) {
                $levels[] = DB::transactionLevel();
            }
        });

        $base = DB::transactionLevel();
        $this->send()->assertCreated();

        $this->assertNotEmpty($levels);
        $this->assertGreaterThan($base, $levels[0], 'the recipients are resolved inside the transaction');
    }

    public function test_a_failure_leaves_nothing(): void
    {
        // The third of five files fails to store, after two are on disk.
        $this->app->instance(AttachmentStore::class, new class extends AttachmentStore
        {
            private int $calls = 0;

            public function store(UploadedFile $file, Model $attachable, User $by): Attachment
            {
                if (++$this->calls === 3) {
                    throw new RuntimeException('The disk is full.');
                }

                return parent::store($file, $attachable, $by);
            }
        });

        $files = array_map(static fn (int $i): UploadedFile => UploadedFile::fake()->create("f{$i}.pdf", 10, 'application/pdf'), range(1, 5));

        $this->send(['attachments' => $files])->assertStatus(500);
        $this->assertNothingWasSent();

        // The notifications' insert fails at the connection.
        $this->app->forgetInstance(AttachmentStore::class);
        $this->app->bind(AttachmentStore::class, AttachmentStore::class);

        DB::connection()->beforeExecuting(static function (string $query): void {
            if (preg_match('/^insert into [`"]?notifications\b/i', $query) === 1) {
                throw new RuntimeException('The notification could not be written.');
            }
        });

        $this->send(['attachments' => [UploadedFile::fake()->image('p.png')]])->assertStatus(500);
        $this->assertNothingWasSent();
    }
}
