<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Services\EmployeePapers;
use App\Modules\HR\Support\PaperDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** HR adds, corrects, replaces and removes papers on the record (employee file design §4, §8). */
class RecordPapersTest extends TestCase
{
    use PaperFixtures;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = Employee::factory()->create();
    }

    private function url(?EmployeeDocument $paper = null, ?Employee $employee = null): string
    {
        return '/api/hr/employees/'.($employee ?? $this->employee)->id.'/filed-documents'.($paper === null ? '' : "/{$paper->id}");
    }

    private function add(array $data, ?Employee $employee = null): TestResponse
    {
        return $this->post($this->url(null, $employee), ['file' => $this->pdf(), ...$data], ['Accept' => 'application/json']);
    }

    public function test_hr_adds_a_paper(): void
    {
        $user = $this->papersUser();

        $id = $this->add(['type' => 14, 'title' => 'مهندس موقع', 'issuer' => 'شركة البناء', 'issued_at' => '2024-05-01'])
            ->assertCreated()
            ->assertJsonPath('message', 'تمت إضافة الورقة.')
            ->assertJsonPath('data.title', 'مهندس موقع')
            ->assertJsonPath('data.issuer', 'شركة البناء')
            ->assertJsonPath('data.issued_at', '2024-05-01')
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('data.expiry', null)
            ->assertJsonPath('data.manageable', true)
            ->assertJsonPath('data.previous', false)
            ->json('data.id');

        $row = EmployeeDocument::findOrFail($id);
        Storage::disk('local')->assertExists($row->file_path);
        $this->assertStringStartsWith("employee-documents/{$this->employee->id}/", $row->file_path);
        $this->assertSame([$user->id, 'ورقة.pdf', 'application/pdf'], [$row->uploaded_by, $row->original_name, $row->mime_type]);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => 'employee_document', 'auditable_id' => $id, 'event' => 'created']);
    }

    public function test_a_paper_without_a_title_takes_its_types_name(): void
    {
        $this->papersUser();

        $this->add(['type' => 6])->assertCreated()->assertJsonPath('data.title', 'السيرة الذاتية');
    }

    public function test_a_one_copy_paper_replaces_the_current_one(): void
    {
        $by = $this->papersUser(['hr.employees.viewIdentity']);
        $papers = app(EmployeePapers::class);
        $details = new PaperDetails(EmployeeDocumentType::Passport, null, null, null, '2030-01-01');

        $first = $papers->add($this->employee, $details, $this->pdf(), $by);
        $second = $papers->add($this->employee, $details, $this->pdf(), $by);
        $third = $papers->add($this->employee, $details, $this->pdf(), $by);
        $current = fn (): array => $this->employee->documents()->current()->pluck('id')->all();

        $this->assertSame([$third->id], $current());
        $this->assertSame([$second->id, $third->id], [$first->fresh()->replaced_by_id, $second->fresh()->replaced_by_id]);

        // A middle one removed keeps the chain; the newest removed gives the one before back.
        $papers->remove($second, 'أُضيفت بالخطأ', $by);
        $this->assertSame($third->id, $first->fresh()->replaced_by_id);
        $papers->remove($third, 'أُضيفت بالخطأ', $by);
        $this->assertSame([$first->id], $current());
        Storage::disk('local')->assertExists($third->file_path);
    }

    public function test_papers_of_other_types_stand_together(): void
    {
        $this->papersUser();

        $this->add(['type' => 15, 'title' => 'سلامة'])->assertCreated();
        $this->add(['type' => 15, 'title' => 'إسعاف'])->assertCreated();

        $this->assertSame(2, $this->employee->documents()->current()->count());
    }

    public function test_a_renewal_of_another_type_names_what_it_replaces(): void
    {
        $this->papersUser();
        $licence = $this->paper($this->employee, EmployeeDocumentType::Other);
        $renewed = $this->add(['type' => 8, 'title' => 'رخصة قيادة', 'replaces_id' => $licence->id])->assertCreated()->json('data.id');
        $this->assertSame($renewed, $licence->fresh()->replaced_by_id);

        $refused = [
            $licence->id, // already replaced
            $this->paper(Employee::factory()->create(), EmployeeDocumentType::Other)->id,
            $this->paper($this->employee, EmployeeDocumentType::CourseCertificate)->id,
            999999,
        ];
        foreach ($refused as $id) {
            $this->add(['type' => 8, 'title' => 'رخصة', 'replaces_id' => $id])->assertUnprocessable()->assertJsonValidationErrors('replaces_id');
        }
        $this->assertCount(4, $this->filesOnDisk()); // three fixtures and the renewal: a refusal leaves none
    }

    public function test_nobody_writes_on_their_own_record(): void
    {
        $refusal = 'أوراقك ترسلها من تطبيق الموظف، ويراجعها شخص آخر.';
        $paper = $this->paper($this->employee, EmployeeDocumentType::Cv);
        $administrator = $this->actingAsAdmin();
        $administrator->update(['employee_id' => $this->employee->id]);
        $holder = fn () => $this->papersUser(employee: Employee::find($this->employee->id));

        foreach ([static fn () => null, $holder] as $act) {
            $act();
            $this->add(['type' => 6])->assertForbidden()->assertJsonPath('message', $refusal);
            $this->patchJson($this->url($paper), ['issuer' => 'x'])->assertForbidden()->assertJsonPath('message', $refusal);
            $this->deleteJson($this->url($paper), ['reason' => 'أُضيفت بالخطأ'])->assertForbidden()->assertJsonPath('message', $refusal);
            $administrator->update(['employee_id' => null]);
        }
        $this->assertCount(1, $this->filesOnDisk());
    }

    public function test_a_type_the_caller_may_not_read_is_refused(): void
    {
        $this->papersUser();
        $refusal = 'لا تملك صلاحية على هذا النوع من الأوراق.';
        $passport = $this->paper($this->employee, EmployeeDocumentType::Passport);
        $other = $this->paper($this->employee, EmployeeDocumentType::Other);

        foreach ([13, 7] as $type) {
            $this->add(['type' => $type])->assertForbidden()->assertJsonPath('message', $refusal);
            $this->patchJson($this->url($other), ['type' => $type])->assertForbidden();
        }
        $this->patchJson($this->url($passport), ['type' => 8, 'title' => 'x'])->assertForbidden();
        $this->deleteJson($this->url($passport), ['reason' => 'أُضيفت بالخطأ'])->assertForbidden();
        $this->assertCount(2, $this->filesOnDisk());
    }

    public function test_the_details_are_checked(): void
    {
        $this->papersUser();
        $wrong = [
            'title'      => ['type' => 14],
            'expires_at' => ['type' => 6, 'issued_at' => '2024-05-02', 'expires_at' => '2024-05-01'],
            'issued_at'  => ['type' => 6, 'issued_at' => $this->day(1)],
            'file'       => ['type' => 6, 'file' => UploadedFile::fake()->create('cv.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')],
        ];
        foreach ($wrong as $field => $data) {
            $this->add($data)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        foreach ([5, 99, null] as $type) {
            $this->add(['type' => $type])->assertUnprocessable()->assertJsonValidationErrors('type');
        }
        $this->add(['type' => 6, 'file' => $this->pdf(kilobytes: 10241)])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->add(['type' => 6, 'issued_at' => $this->day(), 'expires_at' => $this->day(), 'file' => $this->pdf(kilobytes: 10240)])->assertCreated();
    }

    public function test_hr_corrects_the_details(): void
    {
        $this->papersUser();
        $paper = $this->paper($this->employee, EmployeeDocumentType::CourseCertificate, [
            'title' => 'سلامه', 'issuer' => 'مركز', 'expires_at' => $this->day(5), 'expiry_soon_notified_at' => now(), 'expiry_notified_at' => now(),
        ]);

        // What is not sent stays.
        $this->patchJson($this->url($paper), ['title' => 'سلامة'])->assertOk()
            ->assertJsonPath('message', 'تم حفظ التعديل.')
            ->assertJsonPath('data.title', 'سلامة')->assertJsonPath('data.issuer', 'مركز')->assertJsonPath('data.expiry', 'expiring');
        $this->assertNotNull($paper->fresh()->expiry_soon_notified_at);

        // A new date starts its reminders again.
        $this->patchJson($this->url($paper), ['expires_at' => $this->day(-1), 'issuer' => null])->assertOk()
            ->assertJsonPath('data.expiry', 'expired')->assertJsonPath('data.issuer', null);
        $this->assertSame([null, null], [$paper->fresh()->expiry_soon_notified_at, $paper->fresh()->expiry_notified_at]);

        $this->patchJson($this->url($paper), ['title' => null])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->patchJson($this->url($paper), ['issued_at' => $this->day()])->assertUnprocessable()->assertJsonValidationErrors('expires_at');
    }

    public function test_a_type_is_corrected_only_outside_a_chain(): void
    {
        $this->papersUser();
        $cv = $this->paper($this->employee, EmployeeDocumentType::Cv);
        $wrong = $this->paper($this->employee, EmployeeDocumentType::Other);

        $this->patchJson($this->url($wrong), ['type' => 6])->assertUnprocessable()->assertJsonValidationErrors('type'); // a CV is there
        $this->patchJson($this->url($wrong), ['type' => 14, 'title' => 'محاسب'])->assertOk()->assertJsonPath('data.type.value', 14);

        $renewed = $this->add(['type' => 6])->assertCreated()->json('data.id');
        $this->patchJson($this->url($cv), ['type' => 8, 'title' => 'ورقة'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->patchJson($this->url(EmployeeDocument::find($renewed)), ['type' => 8, 'title' => 'ورقة'])->assertUnprocessable()->assertJsonValidationErrors('type');
    }

    public function test_what_is_filed_elsewhere_cannot_be_touched(): void
    {
        $this->papersUser();
        $photo = $this->paper($this->employee, EmployeeDocumentType::PersonalPhoto);

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.0.manageable', false);
        $this->patchJson($this->url($photo), ['issuer' => 'x'])->assertUnprocessable()->assertJsonPath('message', 'لا تُعدَّل هذه الورقة من هنا.');
        $this->deleteJson($this->url($photo), ['reason' => 'أُضيفت بالخطأ'])->assertUnprocessable();
        $this->assertNotSoftDeleted($photo);
    }

    public function test_previous_copies_are_for_managers(): void
    {
        $this->papersUser();
        $old = $this->paper($this->employee, EmployeeDocumentType::Cv, ['expires_at' => $this->day(-3)]);
        $new = $this->add(['type' => 6])->json('data.id');

        $this->getJson($this->url())->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $new);
        $this->getJson($this->url().'?previous=1')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $old->id)->assertJsonPath('data.0.previous', true)->assertJsonPath('data.0.expiry', null);
        $this->getJson($this->url($old).'/file')->assertOk();

        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->getJson($this->url())->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($this->url().'?previous=1')->assertForbidden();
        $this->getJson($this->url($old).'/file')->assertForbidden();
    }

    public function test_the_writes_need_the_permission_over_the_employee(): void
    {
        [$a, $b] = [$this->unit('إدارة أ'), $this->unit('إدارة ب')];
        $theirs = Employee::factory()->create(['department_id' => $b->id]);
        $paper = $this->paper($theirs, EmployeeDocumentType::Cv);

        $refused = function () use ($theirs, $paper): void {
            $this->add(['type' => 6], $theirs)->assertForbidden();
            $this->patchJson($this->url($paper, $theirs), ['issuer' => 'x'])->assertForbidden();
            $this->deleteJson($this->url($paper, $theirs), ['reason' => 'أُضيفت بالخطأ'])->assertForbidden();
        };

        $this->papersUser(scope: ScopeType::Unit, unitId: $a->id);
        $refused();
        $this->actingAsUserWithPermissions(['hr.employees.view', 'hr.employees.update']);
        $refused();
        $this->papersUser(scope: ScopeType::Unit, unitId: $b->id);
        $this->add(['type' => 6], $theirs)->assertCreated();
    }

    public function test_a_failed_save_leaves_no_file(): void
    {
        $by = $this->papersUser();
        EmployeeDocument::creating(static fn () => throw new RuntimeException('no row'));

        try {
            app(EmployeePapers::class)->add($this->employee, new PaperDetails(EmployeeDocumentType::Cv, null, null, null, null), $this->pdf(), $by);
            $this->fail('The row was saved.');
        } catch (RuntimeException $e) {
            $this->assertSame('no row', $e->getMessage());
        } finally {
            EmployeeDocument::flushEventListeners();
        }
        $this->assertSame([], $this->filesOnDisk());
    }

    public function test_removal_keeps_the_reason_and_the_file(): void
    {
        $this->papersUser();
        $paper = $this->paper($this->employee, EmployeeDocumentType::Other);

        $this->deleteJson($this->url($paper))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->deleteJson($this->url($paper), ['reason' => 'لموظف آخر'])->assertOk()->assertJsonPath('message', 'أُزيلت الورقة من الملف.');

        $this->assertSoftDeleted($paper);
        $this->assertSame('لموظف آخر', $paper->fresh()->removal_reason);
        Storage::disk('local')->assertExists($paper->file_path);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => 'employee_document', 'auditable_id' => $paper->id, 'event' => 'deleted']);
        $this->getJson($this->url($paper).'/file')->assertNotFound();
    }
}
