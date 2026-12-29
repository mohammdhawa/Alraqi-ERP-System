<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Exceptions\PaperException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Modules\HR\Services\PaperUploads;
use App\Modules\HR\Support\PaperDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** HR's review of what employees send (employee file design §5). */
class ReviewPapersTest extends TestCase
{
    use PaperFixtures;
    use RefreshDatabase;

    private const URL = '/api/hr/paper-uploads';

    private Employee $employee;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = Employee::factory()->create();
        $this->sender = User::factory()->create(['employee_id' => $this->employee->id, 'must_change_password' => false]);
    }

    /** @return list<int> */
    private function listed(string $query = ''): array
    {
        return $this->getJson(self::URL.$query)->assertOk()->json('data.*.id');
    }

    public function test_accepting_puts_the_same_file_on_the_record(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::ExperienceCertificate, [
            'title' => 'مهندس', 'issuer' => 'شركة', 'issued_at' => '2020-01-01', 'uploaded_by' => $this->sender->id,
        ]);
        $by = $this->papersUser();

        $this->postJson(self::URL."/{$upload->id}/accept", ['title' => 'مهندس موقع', 'issued_at' => '2021-01-01'])->assertOk()
            ->assertJsonPath('message', 'قُبلت الورقة وأُضيفت إلى الملف.')->assertJsonPath('data.title', 'مهندس موقع');

        $paper = $this->employee->documents()->sole();
        $this->assertSame([$upload->file_path, $this->sender->id], [$paper->file_path, $paper->uploaded_by]);
        $this->assertSame(['مهندس موقع', 'شركة', '2021-01-01'], [$paper->title, $paper->issuer, $paper->issued_at->toDateString()]);

        $decided = $upload->fresh();
        $this->assertSame([PaperUploadStatus::Accepted, $by->id, $paper->id], [$decided->status, $decided->decided_by, $decided->employee_document_id]);
        $this->assertSame(['مهندس', '2020-01-01'], [$decided->title, $decided->issued_at->toDateString()]); // what was sent stays
        $this->assertNotNull($decided->decided_at);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->sender->id, 'type' => 'paper.accepted', 'title' => 'قُبلت ورقتك', 'body' => 'شهادة خبرة']);
    }

    public function test_accepting_a_one_copy_paper_replaces_the_current_one(): void
    {
        $old = $this->paper($this->employee, EmployeeDocumentType::Cv);
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->papersUser();

        $id = $this->postJson(self::URL."/{$upload->id}/accept")->assertOk()->json('data.id');

        $this->assertSame($id, $old->fresh()->replaced_by_id);
    }

    public function test_the_first_decision_stands(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $stale = EmployeePaperUpload::findOrFail($upload->id);
        $by = $this->papersUser();
        $details = new PaperDetails(EmployeeDocumentType::Cv, null, null, null, null);
        $uploads = app(PaperUploads::class);

        $uploads->accept($upload, $details, $by);

        foreach ([
            fn () => $uploads->accept($stale, $details, $by),
            fn () => $uploads->reject($stale, 'غير واضحة', $by),
            fn () => $uploads->withdraw($stale),
        ] as $late) {
            try {
                $late();
                $this->fail('A second decision was taken.');
            } catch (PaperException $e) {
                $this->assertSame([409, 'سبق البت في هذه الورقة.'], [$e->statusCode(), $e->getMessage()]);
            }
        }
        $this->assertSame(1, $this->employee->documents()->count());
        Storage::disk('local')->assertExists($upload->file_path);
    }

    public function test_rejecting_tells_the_employee_why(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->papersUser();

        $this->postJson(self::URL."/{$upload->id}/reject")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson(self::URL."/{$upload->id}/reject", ['reason' => 'الصورة غير واضحة'])->assertOk()->assertJsonPath('message', 'رُفضت الورقة.');

        $this->assertDatabaseCount('employee_documents', 0);
        Storage::disk('local')->assertExists($upload->file_path);
        $notice = DB::table('notifications')->where('user_id', $this->sender->id)->sole();
        $this->assertSame(['paper.rejected', 'لم تُقبل ورقتك', 'السيرة الذاتية'], [$notice->type, $notice->title, $notice->body]);
        $this->assertSame([], $this->listed());

        Sanctum::actingAs($this->sender);
        $this->getJson('/api/me/papers')->assertJsonPath('data.uploads.0.rejection_reason', 'الصورة غير واضحة')
            ->assertJsonPath('data.uploads.0.status.value', 3);
    }

    public function test_nobody_decides_their_own(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $refusal = 'أوراقك ترسلها من تطبيق الموظف، ويراجعها شخص آخر.';
        $this->sender->update(['employee_id' => null]);
        $administrator = $this->actingAsAdmin();

        foreach ([$administrator, null] as $as) {
            if ($as === null) {
                $administrator->update(['employee_id' => null]);
                $this->papersUser(employee: $this->employee);
            } else {
                $as->update(['employee_id' => $this->employee->id]);
            }

            $this->assertSame([], $this->listed());
            $this->getJson(self::URL."/{$upload->id}/file")->assertForbidden();
            $this->postJson(self::URL."/{$upload->id}/accept")->assertForbidden()->assertJsonPath('message', $refusal);
            $this->postJson(self::URL."/{$upload->id}/reject", ['reason' => 'غير واضحة'])->assertForbidden();
        }
        $this->assertSame(PaperUploadStatus::Waiting, $upload->fresh()->status);
    }

    public function test_hidden_types_are_absent_from_the_review_list(): void
    {
        $cv = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $passport = $this->uploadOf($this->employee, EmployeeDocumentType::Passport);
        $shamCash = $this->uploadOf($this->employee, EmployeeDocumentType::ShamCash);
        $this->papersUser();

        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $cv->id);
        foreach ([$passport, $shamCash] as $hidden) {
            $this->getJson(self::URL."/{$hidden->id}/file")->assertForbidden();
            $this->postJson(self::URL."/{$hidden->id}/accept")->assertForbidden();
            $this->postJson(self::URL."/{$hidden->id}/reject", ['reason' => 'غير واضحة'])->assertForbidden();
        }

        $this->papersUser(['hr.employees.viewIdentity', 'hr.employees.viewSalary']);
        $this->assertCount(3, $this->listed());
        $this->getJson(self::URL."/{$passport->id}/file")->assertOk();
    }

    public function test_a_correction_to_a_hidden_type_is_refused(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->papersUser();

        $this->postJson(self::URL."/{$upload->id}/accept", ['type' => 13])->assertForbidden();
        $this->assertSame(PaperUploadStatus::Waiting, $upload->fresh()->status);
        $this->assertDatabaseCount('employee_documents', 0);
    }

    public function test_a_scoped_reviewer_follows_todays_unit(): void
    {
        [$a, $b] = [$this->unit('إدارة أ'), $this->unit('إدارة ب')];
        $this->employee->update(['department_id' => $a->id]);
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $reviewerOfA = $this->papersUser(scope: ScopeType::Unit, unitId: $a->id);
        $this->assertSame([$upload->id], $this->listed());

        $this->employee->update(['department_id' => $b->id]);
        Sanctum::actingAs($reviewerOfA);
        $this->assertSame([], $this->listed());
        $this->getJson(self::URL."/{$upload->id}/file")->assertForbidden();
        $this->postJson(self::URL."/{$upload->id}/accept")->assertForbidden();

        $this->papersUser(scope: ScopeType::Unit, unitId: $b->id);
        $this->assertSame([$upload->id], $this->listed());
        $this->postJson(self::URL."/{$upload->id}/accept")->assertOk();
    }

    public function test_the_permission_is_needed(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->actingAsUserWithPermissions(['hr.employees.view', 'hr.employees.update']);

        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL."/{$upload->id}/accept")->assertForbidden();
    }

    public function test_a_leavers_upload_can_be_decided(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->sender->update(['is_active' => false]);
        $this->papersUser();

        $this->postJson(self::URL."/{$upload->id}/accept")->assertOk();
        $this->assertDatabaseCount('notifications', 0);
    }

    /** Corrected to a passport, or removed from the record, it is read there or not at all. */
    public function test_a_decided_uploads_file_is_read_from_the_record_alone(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Other);
        $rejected = $this->uploadOf($this->employee, EmployeeDocumentType::Other, ['status' => PaperUploadStatus::Rejected, 'decided_at' => now()]);
        $this->papersUser(['hr.employees.viewIdentity']);
        $id = $this->postJson(self::URL."/{$upload->id}/accept", ['type' => 13])->assertOk()->json('data.id');

        $this->papersUser();
        $this->getJson("/api/hr/employees/{$this->employee->id}/filed-documents/{$id}/file")->assertForbidden();
        foreach ([$upload, $rejected] as $decided) {
            $this->getJson(self::URL."/{$decided->id}/file")->assertConflict()->assertJsonPath('message', 'سبق البت في هذه الورقة.');
        }
    }

    public function test_a_corrected_type_does_not_keep_the_old_ones_name(): void
    {
        $id = $this->uploadOf($this->employee, EmployeeDocumentType::IdFront);
        $cv = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $named = $this->uploadOf($this->employee, EmployeeDocumentType::IdFront, ['title' => 'جواز قديم']);
        $this->papersUser(['hr.employees.viewIdentity']);

        $this->postJson(self::URL."/{$cv->id}/accept", ['type' => 8])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->postJson(self::URL."/{$id->id}/accept", ['type' => 13])->assertOk()->assertJsonPath('data.title', 'جواز السفر');
        $this->postJson(self::URL."/{$named->id}/accept", ['type' => 13])->assertOk()->assertJsonPath('data.title', 'جواز قديم');

        // A form filled from the upload sends the old name itself; and so does a later correction.
        $paper = $this->paper($this->employee, EmployeeDocumentType::WorkCertificate);
        $this->patchJson("/api/hr/employees/{$this->employee->id}/filed-documents/{$paper->id}", ['type' => 12, 'title' => 'شهادة عمل'])
            ->assertOk()->assertJsonPath('data.title', 'إنذار');
    }

    public function test_the_trail_needs_both_reaches(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Passport, ['original_name' => 'N001234567.pdf']);
        $paper = $this->paper($this->employee, EmployeeDocumentType::Passport);
        $auditor = ['auth.audit.view', 'auth.audit.viewValues', 'hr.employees.view'];

        foreach (['employee_paper_upload' => $upload, 'employee_document' => $paper] as $alias => $row) {
            $log = DB::table('audit_logs')->where('auditable_type', $alias)->where('auditable_id', $row->id)->value('id');
            foreach ([[], ['hr.employees.viewSalary'], ['hr.employees.viewIdentity']] as $some) {
                $this->actingAsUserWithPermissions([...$auditor, ...$some]);
                $this->getJson("/api/auth/audit-logs/{$log}")->assertOk()->assertJsonMissingPath('data.new_values');
            }
            $this->actingAsUserWithPermissions([...$auditor, 'hr.employees.viewSalary', 'hr.employees.viewIdentity']);
            $this->getJson("/api/auth/audit-logs/{$log}")->assertOk()->assertJsonPath('data.new_values.type', 13);
        }
    }

    public function test_a_deleted_employees_upload_is_not_found(): void
    {
        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->actingAsAdmin();
        $this->employee->delete();

        $this->assertSame([], $this->listed());
        $this->getJson(self::URL."/{$upload->id}/file")->assertNotFound();
        $this->postJson(self::URL."/{$upload->id}/accept")->assertNotFound();
        $this->postJson(self::URL."/{$upload->id}/reject", ['reason' => 'غير واضحة'])->assertNotFound();
    }

    public function test_the_list_is_filtered_and_oldest_first(): void
    {
        [$a, $b] = [$this->unit('إدارة أ'), $this->unit('إدارة ب')];
        $this->employee->update(['department_id' => $a->id]);
        $other = Employee::factory()->create(['department_id' => $b->id]);
        $late = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $early = $this->uploadOf($other, EmployeeDocumentType::Other);
        $early->forceFill(['created_at' => now()->subDay()])->save();
        $this->papersUser();

        $this->assertSame([$early->id, $late->id], $this->listed());
        $this->assertSame([$late->id], $this->listed("?department_id={$a->id}"));
        $this->assertSame([$early->id], $this->listed('?type=8'));
        $this->assertSame([$early->id], $this->listed("?employee_id={$other->id}"));
        $this->assertCount(2, $this->listed("?department_id={$a->parent_id}"));
        $this->getJson(self::URL.'?type=99')->assertUnprocessable();
        $this->getJson(self::URL)->assertJsonPath('data.0.employee.id', $other->id)
            ->assertJsonPath('data.0.employee.department', ['id' => $b->id, 'name' => 'إدارة ب']);
    }

    public function test_the_query_count_is_fixed(): void
    {
        $this->papersUser();
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::URL)->assertOk();

            return count(DB::getQueryLog());
        };
        $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $count();
        $one = $count();
        $unit = $this->unit('إدارة أ');
        foreach (range(1, 8) as $n) {
            $this->uploadOf(Employee::factory()->create(['department_id' => $unit->id]), EmployeeDocumentType::Cv);
        }

        $this->assertLessThanOrEqual($one + 1, $count()); // the one more: the units, now that there is one
    }
}
