<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Modules\Approvals\Enums\SkipReason;
use App\Modules\Approvals\Enums\StepStatus;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\Notification;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Enums\Confirmation;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\Documents\Enums\MarkKind;
use App\Modules\Documents\Enums\SignatureSource;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentMark;
use App\Modules\Documents\Models\EmployeeSignature;
use App\Modules\Documents\Models\UnitStamp;
use App\Modules\Documents\Services\Signatures;
use App\Modules\Documents\Services\UnitStamps;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Pdfs;
use Tests\TestCase;

/**
 * The creator signs first, while sending (owner, 2026-12-03): `sign_first`
 * on POST /api/documents, its confirmation, and the creator's card on the
 * step the engine records skipped as theirs.
 */
class CreatorSignsFirstTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, Employee> */
    private array $people = [];

    /** @var array<string, User> */
    private array $accounts = [];

    /** @var array<string, Department> */
    private array $units = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local', ['throw' => false]);

        $this->units['gm'] = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->units['c'] = Department::create(['name' => 'إدارة المالية', 'level' => 2, 'parent_id' => $this->units['gm']->id, 'sector' => 1]);
        $this->units['a1'] = Department::create(['name' => 'قسم الحسابات', 'level' => 3, 'parent_id' => $this->units['c']->id]);
        $this->units['a2'] = Department::create(['name' => 'قسم الميزانية', 'level' => 3, 'parent_id' => $this->units['c']->id]);

        foreach ($this->units as $key => $unit) {
            $employee = Employee::factory()->create();
            $this->people[$key] = $employee;
            $this->accounts[$key] = User::factory()->create(['employee_id' => $employee->id, 'must_change_password' => false]);
            $unit->update(['manager_id' => $employee->id]);

            app(UnitStamps::class)->replace($unit, UploadedFile::fake()->image('stamp.png', 300, 300), $this->accounts[$key]);
            app(Signatures::class)->draw($employee, UploadedFile::fake()->image('s.png', 600, 200), SignatureSource::App, $this->accounts[$key]);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function send(string $as, array $overrides = []): TestResponse
    {
        Sanctum::actingAs($this->accounts[$as]);

        return $this->post('/api/documents', array_merge([
            'title'        => 'تعميم داخلي',
            'file'         => UploadedFile::fake()->createWithContent('letter.pdf', Pdfs::plain()),
            'approvers'    => [$this->people['a1']->id],
            'sign_first'   => '1',
            'confirmed_by' => Confirmation::Biometric->value,
        ], $overrides), ['Accept' => 'application/json']);
    }

    public function test_signing_first_needs_a_confirmation(): void
    {
        $this->send('c', ['confirmed_by' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirmed_by' => 'تأكيد الهوية مطلوب.']);

        $this->assertSame(0, Document::query()->count());
    }

    public function test_a_password_confirmation_needs_the_password(): void
    {
        $this->send('c', ['confirmed_by' => Confirmation::Password->value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => 'كلمة المرور مطلوبة للتأكيد.']);
    }

    public function test_signing_first_needs_no_other_approver(): void
    {
        $this->send('c', ['approvers' => null])->assertJsonMissingValidationErrors('approvers');
    }

    public function test_without_signing_first_one_approver_is_still_needed(): void
    {
        $this->send('c', ['approvers' => null, 'sign_first' => '0', 'confirmed_by' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approvers' => 'اختر معتمداً واحداً على الأقل.']);
    }

    public function test_without_signing_first_no_confirmation_is_asked(): void
    {
        $this->send('c', ['sign_first' => '0', 'confirmed_by' => null])->assertCreated();
    }

    private function document(): Document
    {
        return Document::query()->latest('id')->firstOrFail();
    }

    /**
     * @return array<int, int>
     */
    private function approverIds(Document $document): array
    {
        return $document->approval->steps->pluck('approver_id')->all();
    }

    private function stepOf(Document $document, string $key, int $order): ApprovalStep
    {
        return $document->approval()->firstOrFail()->steps()
            ->where('approver_id', $this->people[$key]->id)
            ->where('step_order', $order)
            ->firstOrFail();
    }

    private function decide(Document $document, string $as): TestResponse
    {
        Sanctum::actingAs($this->accounts[$as]);

        return $this->postJson("/api/documents/{$document->id}/decision", [
            'decision'     => 'approve',
            'confirmed_by' => Confirmation::Biometric->value,
        ]);
    }

    private function assertNothingStored(): void
    {
        $this->assertSame(0, Document::withTrashed()->count());
        $this->assertSame(0, DocumentMark::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('documents'));
    }

    public function test_the_creator_signs_first_with_the_password(): void
    {
        $response = $this->send('c', [
            'approvers'    => [$this->people['a1']->id],
            'confirmed_by' => Confirmation::Password->value,
            'password'     => 'password',
        ]);

        $response->assertCreated()->assertJsonPath('message', 'تم إرسال المستند للاعتماد.');
        $document = $this->document();

        // The engine's route: the creator's own step, skipped as theirs.
        $this->assertSame([$this->people['c']->id, $this->people['a1']->id, $this->people['gm']->id], $this->approverIds($document));
        $own = $this->stepOf($document, 'c', 1);
        $this->assertSame(StepStatus::Skipped, $own->status);
        $this->assertSame(SkipReason::Requester, $own->skip_reason);
        $this->assertSame(2, $document->approval->currentOrder());

        // The creator's card, first, on that step.
        $mark = $document->marks()->sole();
        $this->assertSame(1, $mark->position);
        $this->assertSame(MarkKind::ApprovalCard, $mark->kind);
        $this->assertSame($own->id, $mark->approval_step_id);
        $this->assertSame($this->people['c']->id, $mark->employee_id);
        $this->assertSame($this->units['c']->id, $mark->unit_id);
        $this->assertSame(app(UnitStamps::class)->current($this->units['c'])->id, $mark->stamp_id);
        $this->assertSame(Confirmation::Password, $mark->confirmed_by);
        $this->assertFalse($mark->decisive);

        $this->assertNotNull($document->printed_path);
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('local')->get($document->printed_path));

        // The document reports the creator's step as approved.
        $response->assertJsonPath('data.steps.0.approver.id', $this->people['c']->id)
            ->assertJsonPath('data.steps.0.status.value', StepStatus::Approved->value)
            ->assertJsonPath('data.steps.0.status.label', 'موافقة')
            ->assertJsonPath('data.steps.0.skip_reason', null)
            ->assertJsonPath('data.steps.0.acted_at', $mark->marked_at->toIso8601String())
            ->assertJsonPath('data.steps.1.status.value', StepStatus::Pending->value)
            ->assertJsonPath('data.has_printed_copy', true);

        // The next approver is told; the creator is not.
        $this->assertSame(1, Notification::query()->where('user_id', $this->accounts['a1']->id)->count());
        $this->assertSame(0, Notification::query()->where('user_id', $this->accounts['c']->id)->count());
    }

    public function test_a_fingerprint_needs_no_password(): void
    {
        $this->send('c')->assertCreated();

        $this->assertSame(Confirmation::Biometric, $this->document()->marks()->sole()->confirmed_by);
    }

    public function test_the_creator_signs_first_alone(): void
    {
        $this->send('c', ['approvers' => null])->assertCreated();
        $document = $this->document();

        $this->assertSame([$this->people['c']->id, $this->people['gm']->id], $this->approverIds($document));
        $this->assertSame(StepStatus::Pending, $this->stepOf($document, 'gm', 2)->status);
        $this->assertSame(1, Notification::query()->where('user_id', $this->accounts['gm']->id)->count());

        $this->decide($document, 'gm')->assertOk();
        $this->assertSame(DocumentStatus::Approved, $document->fresh()->status);
        $this->assertSame(
            [$this->people['c']->id, $this->people['gm']->id],
            $document->marks()->get()->pluck('employee_id')->all(),
        );
    }

    public function test_a_wrong_password_stores_nothing(): void
    {
        $this->send('c', ['confirmed_by' => Confirmation::Password->value, 'password' => 'not-the-password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password' => 'كلمة المرور غير صحيحة.']);

        $this->assertNothingStored();
    }

    public function test_no_signature_asks_for_the_pad_then_sends(): void
    {
        EmployeeSignature::query()->where('employee_id', $this->people['c']->id)->delete();

        $this->send('c')->assertStatus(428);
        $this->assertNothingStored();

        app(Signatures::class)->draw($this->people['c'], UploadedFile::fake()->image('s.png', 600, 200), SignatureSource::App, $this->accounts['c']);

        $this->send('c')->assertCreated();
        $this->assertSame($this->people['c']->id, $this->document()->marks()->sole()->employee_id);
    }

    public function test_a_missing_stamp_stores_nothing_and_tells_the_administrators_once(): void
    {
        $this->seedRbac();
        $admin = User::factory()->create(['must_change_password' => false]);
        $admin->roles()->attach(Role::query()->where('name', User::SUPER_ADMIN_ROLE)->value('id'));

        $unit = $this->units['c'];
        UnitStamp::query()->where('department_id', $unit->id)->update(['replaced_at' => now()]);
        Cache::forget(UnitStamps::missingKey($unit));

        $refusal = "لم يُرفع الختم الرسمي لوحدتك «{$unit->name}» بعد، ولا يمكن التوقيع قبل رفعه. تم إبلاغ مدير النظام.";
        $this->send('c')->assertUnprocessable()->assertJsonPath('message', $refusal);
        $this->send('c')->assertUnprocessable()->assertJsonPath('message', $refusal);

        $this->assertNothingStored();
        $this->assertSame(1, Notification::query()->where('user_id', $admin->id)->where('title', 'ختم وحدة غير مرفوع')->count());
    }

    public function test_the_general_manager_signs_first_and_the_named_manager_decides(): void
    {
        $this->send('gm', ['approvers' => [$this->people['a1']->id]])->assertCreated()
            ->assertJsonPath('data.steps.0.status.value', StepStatus::Approved->value);
        $document = $this->document();

        $this->assertSame([$this->people['gm']->id, $this->people['a1']->id, $this->people['gm']->id], $this->approverIds($document));
        $this->assertSame(StepStatus::Skipped, $this->stepOf($document, 'gm', 3)->status);
        $this->assertSame(StepStatus::Pending, $this->stepOf($document, 'a1', 2)->status);

        $this->decide($document, 'a1')->assertOk();

        $this->assertSame(DocumentStatus::Approved, $document->fresh()->status);
        $this->assertSame(
            [$this->people['gm']->id, $this->people['a1']->id],
            $document->marks()->get()->pluck('employee_id')->all(),
        );
    }

    public function test_the_general_manager_still_names_one_manager(): void
    {
        $this->send('gm', ['approvers' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approvers' => 'اختر معتمداً واحداً على الأقل.']);

        $this->assertNothingStored();
    }

    public function test_naming_oneself_is_still_refused(): void
    {
        $this->send('c', ['approvers' => [$this->people['c']->id]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'لا يمكنك اختيار نفسك معتمداً.');

        $this->assertNothingStored();
    }

    public function test_the_engine_still_reads_the_step_as_skipped(): void
    {
        $this->send('c')->assertCreated();
        $document = $this->document();

        $this->assertSame(StepStatus::Skipped, $this->stepOf($document, 'c', 1)->fresh()->status);
        $this->assertSame(SkipReason::Requester, $this->stepOf($document, 'c', 1)->fresh()->skip_reason);

        // The engine's own screen reads its own record.
        Sanctum::actingAs($this->accounts['c']);
        $this->getJson("/api/approvals/{$document->approval->id}")
            ->assertOk()
            ->assertJsonPath('data.steps.0.status', StepStatus::Skipped->value);
    }

    /** Owner, 2026-12-03: the creator's own card does not lock the document. */
    public function test_the_creator_may_delete_until_another_approver_acts(): void
    {
        $this->send('c')->assertCreated();
        $document = $this->document();

        Sanctum::actingAs($this->accounts['c']);
        $this->deleteJson("/api/documents/{$document->id}")->assertOk();
        $this->assertSoftDeleted($document);

        $this->send('c')->assertCreated();
        $second = $this->document();
        $this->decide($second, 'a1')->assertOk();

        Sanctum::actingAs($this->accounts['c']);
        $this->deleteJson("/api/documents/{$second->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'لا يمكن حذف مستند بعد أول توقيع عليه.');
    }
}
