<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Auth\Models\Notification;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\Requests\Enums\AttachmentRule;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Shared\Services\AttachmentStore;
use App\Shared\Support\NotificationEventCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SendRequestTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(AttachmentStore::DISK);
        $this->company();
    }

    private function pdf(string $name = 'ورقة.pdf', int $kilobytes = 100): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
    }

    private function assertNothingLeft(): void
    {
        $this->assertSame(0, AdministrativeRequest::count());
        $this->assertSame([], Storage::disk(AttachmentStore::DISK)->allFiles());
    }

    public function test_what_is_offered(): void
    {
        $this->addedType(['name' => 'ب', 'description' => 'شرح', 'attachment' => AttachmentRule::Required]);
        $this->addedType(['name' => 'أ']);
        $this->addedType(['name' => 'متوقف', 'is_active' => false]);
        $this->addedType(['name' => 'محذوف'])->delete();
        $byManager = $this->addedType(['name' => 'ج', 'route' => ['manager']]);

        $this->as($this->staff);
        $types = $this->getJson('/api/me/requests/types')->assertOk()->json('data');
        $this->assertSame(['تعديل بيانات', 'طلب عام', 'أ', 'ب', 'ج'], array_column($types, 'name'));
        $this->assertSame(['data_change', 'text', 'text', 'text', 'text'], array_column($types, 'form'));
        $this->assertSame([
            'id'          => $types[3]['id'], 'key' => null, 'name' => 'ب', 'description' => 'شرح',
            'attachment'  => ['value' => 3, 'label' => 'مطلوب'], 'form' => 'text', 'waiting' => false,
        ], $types[3]);

        // Nobody is above المدير العام.
        $this->as($this->gm);
        $this->assertNotContains('ج', array_column($this->getJson('/api/me/requests/types')->json('data'), 'name'));
        $this->send($this->gm, $byManager, ['text' => 'نص الطلب'])->assertUnprocessable()->assertJsonValidationErrors(['type_id' => 'هذا النوع من الطلبات غير متاح الآن.']);
    }

    public function test_a_text_is_required(): void
    {
        foreach ([$this->typeOf(RequestKind::General), $this->addedType()] as $type) {
            foreach ([[], ['text' => ''], ['text' => '   '], ['text' => str_repeat('س', 2001)]] as $body) {
                $this->send($this->staff, $type, $body)->assertUnprocessable()->assertJsonValidationErrors('text');
            }
            $this->send($this->staff, $type, ['text' => 'نص', 'changes' => ['phone' => '1']])->assertUnprocessable()->assertJsonValidationErrors('changes');
        }
        $this->assertNothingLeft();

        $request = $this->sent(body: ['text' => '  أرجو تزويدي بنسخة من النظام الداخلي.  ']);
        $this->assertSame(['أرجو تزويدي بنسخة من النظام الداخلي.', 'طلب عام', null, RequestStatus::Pending], [$request->text, $request->type_name, $request->details, $request->status]);
    }

    public function test_attachments_by_the_type(): void
    {
        $none = $this->addedType();
        $required = $this->addedType(['attachment' => AttachmentRule::Required]);
        $optional = $this->typeOf(RequestKind::General);
        $with = fn (UploadedFile ...$files): array => ['text' => 'نص', 'attachments' => $files];

        $this->send($this->staff, $none, $with($this->pdf()))->assertUnprocessable()->assertJsonValidationErrors(['attachments' => 'هذا الطلب لا يقبل مرفقات.']);
        $this->send($this->staff, $required, ['text' => 'نص'])->assertUnprocessable()->assertJsonValidationErrors(['attachments' => 'يجب إرفاق ملف.']);
        $this->send($this->staff, $required, $with(...array_map(fn (): UploadedFile => $this->pdf(), range(1, 6))))->assertUnprocessable()->assertJsonValidationErrors('attachments');
        $this->send($this->staff, $optional, $with($this->pdf(kilobytes: 10241)))->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
        $this->send($this->staff, $optional, $with(UploadedFile::fake()->create('برنامج.exe', 10, 'application/x-msdownload')))->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
        $this->assertNothingLeft();

        $this->assertCount(0, $this->sent()->attachments);
        $files = $this->sent($this->staff, $required, $with($this->pdf('الأولى.pdf'), $this->pdf('الثانية.pdf')))->attachments;
        $this->assertSame(['الأولى.pdf', 'الثانية.pdf'], $files->pluck('original_name')->all());
        $this->assertCount(2, Storage::disk(AttachmentStore::DISK)->allFiles());
    }

    public function test_an_empty_post_refuses(): void
    {
        $body = ['text' => 'نص', 'attachments' => [$this->pdf()]];

        $this->accountOf($this->hrManager)->update(['is_active' => false]);
        $this->send($this->staff, $this->typeOf(RequestKind::General), $body)->assertUnprocessable()
            ->assertJsonPath('message', "لا يمكن تقديم الطلب: المعتمد «{$this->hrManager->full_name}» ليس لديه حساب فعّال.");

        $this->hrUnit->update(['manager_id' => null]);
        $this->send($this->staff, $this->typeOf(RequestKind::General), $body)->assertUnprocessable()
            ->assertJsonPath('message', 'لا يمكن تقديم الطلب: منصب مدير «الموارد البشرية» شاغر.');

        $this->assertNothingLeft();
    }

    public function test_who_may_send(): void
    {
        $general = $this->typeOf(RequestKind::General);
        $this->staff->update(['status' => EmployeeStatus::Suspended]);
        $this->send($this->staff, $general, ['text' => 'نص'])->assertUnprocessable()->assertJsonPath('message', 'لا يمكن تنفيذ هذا الإجراء: الموظف ليس على رأس عمله.');

        $this->actingAsRolelessUser();
        $this->postJson('/api/me/requests', ['type_id' => $general->id, 'text' => 'نص'])->assertForbidden();
        $this->getJson('/api/me/requests/types')->assertForbidden();

        $off = $this->addedType(['is_active' => false]);
        ($gone = $this->addedType())->delete();
        foreach ([$off->id, $gone->id, 999] as $id) {
            $this->as($this->manager);
            $this->postJson('/api/me/requests', ['type_id' => $id, 'text' => 'نص'])->assertUnprocessable()
                ->assertJsonValidationErrors(['type_id' => 'هذا النوع من الطلبات غير متاح الآن.']);
        }
        $this->assertNothingLeft();
    }

    public function test_the_approver_is_told(): void
    {
        $request = $this->sent(body: ['text' => str_repeat('س', 200)]);

        $told = Notification::query()->where('type', NotificationEventCatalogue::APPROVAL_STEP_PENDING)->sole();
        $this->assertSame(
            [$this->accountOf($this->manager)->id, 'طلب عام جديد', "{$this->staff->full_name} أرسل طلباً.", 'administrative_request', $request->id],
            [(int) $told->user_id, $told->title, $told->body, $told->reference_type, (int) $told->reference_id],
        );

        $this->as($this->manager);
        $line = $this->getJson('/api/me/approvals')->assertOk()->json('data.0.subject');
        $this->assertSame("طلب عام: {$this->staff->full_name}", $line['title']);
        $this->assertSame(81, mb_strlen($line['summary']));   // the first 80, and «…»
    }
}
