<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\HR\Enums\Governorate;
use App\Modules\HR\Enums\MaritalStatus;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Shared\Services\AttachmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DataChangeTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(AttachmentStore::DISK);
        $this->company();
        $this->staff->update(['phone' => '0933000111', 'phone_secondary' => null, 'address' => 'دمشق', 'residence_governorate' => Governorate::cases()[0],
            'marital_status' => MaritalStatus::Single, 'wives_count' => 0, 'sons_count' => 1, 'daughters_count' => 0]);
    }

    private function ask(array $changes, array $with = []): TestResponse
    {
        return $this->send($this->staff, $this->typeOf(RequestKind::DataChange), ['changes' => $changes, ...$with]);
    }

    private function asked(array $changes, array $with = []): AdministrativeRequest
    {
        return AdministrativeRequest::findOrFail($this->ask($changes, $with)->assertCreated()->json('data.id'));
    }

    public function test_only_what_was_asked_is_written(): void
    {
        $request = $this->asked(['phone' => ' 0944000111 ', 'sons_count' => 1]);
        $this->assertEquals(['changes' => ['phone' => ['from' => '0933000111', 'to' => '0944000111']]], $request->details);   // MySQL keeps JSON keys in an order of its own
        $this->assertSame('0933000111', $this->staff->fresh()->phone);

        $this->staff->update(['address' => 'حلب']);   // HR, meanwhile
        $this->decide($request, $this->hrManager, true)->assertOk();

        $after = $this->staff->fresh();
        $this->assertSame(['0944000111', 'حلب', 1], [$after->phone, $after->address, $after->sons_count]);
    }

    /** The longest the form takes is the longest the record holds: MySQL refuses more, at the approval. */
    public function test_the_longest_texts_are_written(): void
    {
        $longest = ['phone' => str_repeat('1', 50), 'phone_secondary' => str_repeat('2', 50), 'address' => str_repeat('س', 255)];
        $this->decide($this->asked($longest), $this->hrManager, true)->assertOk();

        $this->assertEquals($longest, $this->staff->fresh()->only(array_keys($longest)));
    }

    public function test_what_may_be_asked(): void
    {
        foreach ([[], ['phone' => '0933000111'], ['phone_secondary' => ''], ['sons_count' => '1']] as $nothing) {
            $this->ask($nothing)->assertUnprocessable()->assertJsonValidationErrors(['changes' => 'لم تغيّر شيئاً.']);
        }
        foreach (['email' => 'a@b.test', 'national_id' => '1', 'salary' => 5, 'department_id' => 1] as $field => $value) {
            $this->ask(['phone' => '0944000111', $field => $value])->assertUnprocessable()->assertJsonValidationErrors(['changes' => 'لا يمكن طلب تغيير هذه البيانات من هنا.']);
        }
        foreach (['phone' => str_repeat('1', 51), 'phone_secondary' => str_repeat('1', 51), 'address' => str_repeat('س', 256), 'residence_governorate' => 99,
            'marital_status' => 9, 'wives_count' => 5, 'sons_count' => -1, 'daughters_count' => 51] as $field => $value) {
            $this->ask([$field => $value])->assertUnprocessable()->assertJsonValidationErrors("changes.{$field}");
        }
        $this->assertSame(0, AdministrativeRequest::count());

        $request = $this->asked(['residence_governorate' => (string) Governorate::cases()[2]->value, 'daughters_count' => '2', 'phone' => ''], ['text' => 'انتقلت إلى منزل جديد']);
        $this->assertSame('انتقلت إلى منزل جديد', $request->text);
        $this->assertEquals(['changes' => [
            'phone'                 => ['from' => '0933000111', 'to' => null],
            'residence_governorate' => ['from' => Governorate::cases()[0]->value, 'to' => Governorate::cases()[2]->value],
            'daughters_count'       => ['from' => 0, 'to' => 2],
        ]], $request->details);

        $this->decide($request, $this->hrManager, true)->assertOk();
        $after = $this->staff->fresh();
        $this->assertSame([null, Governorate::cases()[2], 2], [$after->phone, $after->residence_governorate, $after->daughters_count]);
    }

    public function test_what_the_form_needs(): void
    {
        $this->as($this->staff);
        $type = $this->getJson('/api/me/requests/types')->assertOk()->json('data.0');

        $this->assertSame([
            'phone' => '0933000111', 'phone_secondary' => null, 'residence_governorate' => Governorate::cases()[0]->value, 'address' => 'دمشق',
            'marital_status' => MaritalStatus::Single->value, 'wives_count' => 0, 'sons_count' => 1, 'daughters_count' => 0,
        ], $type['current']);
        $this->assertSame(['governorates' => Governorate::options(), 'marital_statuses' => MaritalStatus::options()], $type['options']);
        $this->assertFalse($type['waiting']);

        $this->asked(['phone' => '0944000111']);
        $types = $this->getJson('/api/me/requests/types')->json('data');
        $this->assertSame([true, false], [$types[0]['waiting'], $types[1]['waiting']]);
        $this->assertArrayNotHasKey('current', $types[1]);
    }

    public function test_wives_follow_the_marital_status(): void
    {
        $this->ask(['wives_count' => 2])->assertUnprocessable()->assertJsonValidationErrors(['changes' => 'عدد الزوجات يُحدَّد للموظف المتزوج فقط.']);

        $married = $this->asked(['marital_status' => MaritalStatus::Married->value, 'wives_count' => 1]);
        $this->decide($married, $this->hrManager, true)->assertOk();
        $this->assertSame(1, $this->staff->fresh()->wives_count);

        // A form that sends back what it was given says one wife still.
        $widowed = $this->asked(['marital_status' => MaritalStatus::Widowed->value, 'wives_count' => 1]);
        $this->assertEquals(['from' => 1, 'to' => 0], $widowed->details['changes']['wives_count']);
        $this->decide($widowed, $this->hrManager, true)->assertOk();
        $after = $this->staff->fresh();
        $this->assertSame([MaritalStatus::Widowed, 0], [$after->marital_status, $after->wives_count]);
    }

    public function test_the_record_moved_meanwhile(): void
    {
        $phone = $this->asked(['phone' => '0944000111']);
        $this->staff->update(['phone' => '0955000222']);
        $this->decide($phone, $this->hrManager, true)->assertOk();
        $this->assertSame('0944000111', $this->staff->fresh()->phone);

        $this->staff->update(['marital_status' => MaritalStatus::Married, 'wives_count' => 1]);
        $wives = $this->asked(['wives_count' => 2, 'address' => 'حمص']);
        $this->staff->update(['marital_status' => MaritalStatus::Divorced, 'wives_count' => 0]);
        $this->decide($wives, $this->hrManager, true)->assertUnprocessable()->assertJsonPath('message', 'عدد الزوجات يُحدَّد للموظف المتزوج فقط.');
        $after = $this->staff->fresh();
        $this->assertSame([RequestStatus::Pending, 0, 'دمشق'], [$wives->refresh()->status, $after->wives_count, $after->address]);
        $this->assertTrue($wives->approval->isPending());

        $this->decide($wives, $this->hrManager, false, 'تغيّرت حالتك')->assertOk();
    }

    public function test_one_change_at_a_time(): void
    {
        $file = ['attachments' => [UploadedFile::fake()->create('قيد.pdf', 10, 'application/pdf')]];
        $first = $this->asked(['phone' => '0944000111']);

        $this->ask(['address' => 'حمص'], $file)->assertConflict()->assertJsonPath('message', 'لديك طلب من هذا النوع بانتظار القرار.');
        $this->assertSame([1, []], [AdministrativeRequest::count(), Storage::disk(AttachmentStore::DISK)->allFiles()]);

        $this->decide($first, $this->hrManager, false, 'الرقم غير صحيح')->assertOk();
        $second = $this->asked(['address' => 'حمص'], $file);
        $this->as($this->staff);
        $this->postJson("/api/approvals/{$second->approval->id}/withdraw")->assertOk();
        $this->asked(['address' => 'حمص']);

        $this->sent();
        $this->sent();
    }

    public function test_the_approver_needs_no_permission(): void
    {
        $account = $this->accountOf($this->hrManager);
        $this->assertCount(0, $account->roles);

        $this->decide($this->asked(['phone' => '0944000111']), $this->hrManager, true)->assertOk();

        $row = DB::table('audit_logs')->where('auditable_type', 'employee')->where('auditable_id', $this->staff->id)->where('event', 'updated')->orderByDesc('id')->first();
        $this->assertSame($account->id, (int) $row->user_id);
        $this->assertStringContainsString('0944000111', $row->new_values);
    }

    public function test_a_refusal_writes_nothing(): void
    {
        $this->decide($this->asked(['phone' => '0944000111']), $this->hrManager, false, 'غير واضح')->assertOk();
        $this->assertSame('0933000111', $this->staff->fresh()->phone);
    }

    public function test_the_summary(): void
    {
        $this->asked(['address' => 'حمص', 'phone' => '0944000111']);

        $this->as($this->hrManager);
        $line = $this->getJson('/api/me/approvals')->assertOk()->json('data.0.subject');
        $this->assertSame(["تعديل بيانات: {$this->staff->full_name}", 'الهاتف، العنوان'], [$line['title'], $line['summary']]);
    }
}
