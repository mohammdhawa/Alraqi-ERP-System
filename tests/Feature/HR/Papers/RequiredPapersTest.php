<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Documents\Enums\DocumentKind;
use App\Modules\Documents\Enums\DocumentOrigin;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\Documents\Models\Document;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\HR\Models\JobTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The papers HR requires, and where each employee stands (employee file design §6). */
class RequiredPapersTest extends TestCase
{
    use PaperFixtures;
    use RefreshDatabase;

    private const URL = '/api/hr/paper-requirements';

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = Employee::factory()->create();
    }

    /** @return array<int, string> type → state, as HR reads them */
    private function states(?Employee $employee = null): array
    {
        $rows = $this->getJson('/api/hr/employees/'.($employee ?? $this->employee)->id.'/required-papers')->assertOk()->json('data');

        return array_combine(array_column(array_column($rows, 'type'), 'value'), array_column(array_column($rows, 'state'), 'value'));
    }

    private function filedFrom(DocumentStatus $status): Document
    {
        $sender = Employee::factory()->create();
        $unit = $this->unit('وحدة '.uniqid());

        return Document::create([
            'kind' => DocumentKind::ToEmployee, 'origin' => DocumentOrigin::Uploaded, 'title' => 'شهادة',
            'creator_id' => $sender->id, 'creator_unit_id' => $unit->id, 'register_unit_id' => $unit->id,
            'created_by' => User::factory()->create(['employee_id' => $sender->id])->id,
            'status' => $status, 'recipient_id' => $this->employee->id, 'filing_type' => EmployeeDocumentType::WorkCertificate,
            'sent_at' => now(), 'folder' => 'f-'.uniqid(), 'original_path' => 'documents/x/original.pdf',
        ]);
    }

    public function test_nothing_is_required_at_first(): void
    {
        $this->papersUser();

        $this->assertSame([], $this->states());
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.requirements', [])->assertJsonPath('data.editable', true);
    }

    public function test_the_types_say_what_hr_may_do_with_each(): void
    {
        $this->papersUser();
        $types = collect($this->getJson(self::URL)->assertOk()->json('data.types'))->keyBy('value');

        $this->assertCount(15, $types);
        $this->assertSame([5], $types->where('hr_adds', false)->keys()->all());
        $this->assertSame([1, 2, 13], $types->where('needs', 'hr.employees.viewIdentity')->keys()->all());
        $this->assertSame([4, 7, 9, 10], $types->where('needs', 'hr.employees.viewSalary')->keys()->all());
        $this->assertCount(8, $types->whereNull('needs'));
    }

    public function test_the_four_states(): void
    {
        $this->requirePapers(EmployeeDocumentType::IdFront, EmployeeDocumentType::Passport, EmployeeDocumentType::Cv, EmployeeDocumentType::GraduationCertificate);
        $this->paper($this->employee, EmployeeDocumentType::IdFront, ['expires_at' => $this->day()]); // valid through today
        $this->paper($this->employee, EmployeeDocumentType::Passport, ['expires_at' => $this->day(-1)]);
        $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
        $this->papersUser(['hr.employees.viewIdentity']);

        $this->assertSame([1 => 'present', 3 => 'missing', 6 => 'waiting', 13 => 'expired'], $this->states());
        $this->getJson("/api/hr/employees/{$this->employee->id}/required-papers")
            ->assertJsonPath('data.0', ['type' => ['value' => 1, 'label' => 'صورة الهوية - الوجه'], 'state' => ['value' => 'present', 'label' => 'موجودة']]);

        // A renewal waiting is what HR has to do, not the employee.
        $this->uploadOf($this->employee, EmployeeDocumentType::Passport);
        $this->assertSame('waiting', $this->states()[13]);
    }

    public function test_one_valid_certificate_is_enough(): void
    {
        $this->requirePapers(EmployeeDocumentType::CourseCertificate);
        $this->papersUser();
        $this->paper($this->employee, EmployeeDocumentType::CourseCertificate, ['expires_at' => $this->day(-1)]);
        $this->assertSame([15 => 'expired'], $this->states());
        $this->paper($this->employee, EmployeeDocumentType::CourseCertificate);
        $this->assertSame([15 => 'present'], $this->states());
    }

    public function test_what_does_not_count(): void
    {
        $this->requirePapers(EmployeeDocumentType::WorkCertificate, EmployeeDocumentType::Cv);
        $this->papersUser();
        $this->paper($this->employee, EmployeeDocumentType::WorkCertificate, ['document_id' => $this->filedFrom(DocumentStatus::Refused)->id]);
        $this->paper($this->employee, EmployeeDocumentType::Cv)->delete();
        $this->assertSame([6 => 'missing', 11 => 'missing'], $this->states());

        $this->paper($this->employee, EmployeeDocumentType::WorkCertificate, ['document_id' => $this->filedFrom(DocumentStatus::Signed)->id]);
        $this->assertSame('present', $this->states()[11]);
    }

    public function test_a_line_for_some_titles(): void
    {
        $driver = JobTitle::create(['name' => 'سائق']);
        $this->papersUser();
        $this->putJson(self::URL, ['requirements' => [['type' => 8, 'for_everyone' => false, 'job_title_ids' => [$driver->id]]]])->assertOk();

        $this->assertSame([], $this->states());
        $this->employee->update(['job_title_id' => $driver->id]);
        $this->assertSame([8 => 'missing'], $this->states());
    }

    public function test_someone_who_left_needs_nothing(): void
    {
        $this->requirePapers(EmployeeDocumentType::Cv);
        $this->employee->update(['status' => EmployeeStatus::Terminated]);
        $this->papersUser();

        $this->assertSame([], $this->states());
    }

    public function test_saving_the_list(): void
    {
        [$driver, $guard] = [JobTitle::create(['name' => 'سائق']), JobTitle::create(['name' => 'حارس'])];
        $this->requirePapers(EmployeeDocumentType::Cv, EmployeeDocumentType::Passport);
        $this->papersUser();

        $this->putJson(self::URL, ['requirements' => [
            ['type' => 13, 'for_everyone' => true],
            ['type' => 8, 'for_everyone' => false, 'job_title_ids' => [$driver->id, $guard->id]],
        ]])->assertOk()->assertJsonPath('message', 'تم حفظ الأوراق المطلوبة.')
            ->assertJsonCount(2, 'data.requirements')
            ->assertJsonPath('data.requirements.0.type', ['value' => 8, 'label' => 'أخرى'])
            ->assertJsonPath('data.requirements.0.job_titles.0', ['id' => $driver->id, 'name' => 'سائق'])
            ->assertJsonPath('data.requirements.1.for_everyone', true);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => 'employee_paper_requirement', 'event' => 'deleted']);

        // The titles are a pivot: their change is written to the trail by hand.
        $line = EmployeePaperRequirement::query()->where('type', 8)->sole();
        $audited = fn (): int => DB::table('audit_logs')->where('auditable_type', 'employee_paper_requirement')->where('auditable_id', $line->id)->count();
        $before = $audited();
        $body = fn (array $titles): array => ['requirements' => [['type' => 8, 'for_everyone' => false, 'job_title_ids' => $titles]]];
        $this->putJson(self::URL, $body([$guard->id, $driver->id]))->assertOk();
        $this->assertSame($before, $audited());
        $this->putJson(self::URL, $body([$guard->id]))->assertOk();
        $this->assertSame($before + 1, $audited());

        $this->putJson(self::URL, ['requirements' => []])->assertOk();
        $this->assertSame(0, EmployeePaperRequirement::query()->count());
    }

    public function test_the_list_is_checked(): void
    {
        $this->papersUser();
        $this->putJson(self::URL, [])->assertUnprocessable()->assertJsonValidationErrors('requirements');
        foreach ([
            'requirements.0.job_title_ids'   => [['type' => 8, 'for_everyone' => false]],
            'requirements.0.job_title_ids.0' => [['type' => 8, 'for_everyone' => false, 'job_title_ids' => [999]]],
            'requirements.0.type'            => [['type' => 99, 'for_everyone' => true]],
            'requirements.1.type'            => [['type' => 8, 'for_everyone' => true], ['type' => 8, 'for_everyone' => true]],
        ] as $field => $lines) {
            $this->putJson(self::URL, ['requirements' => $lines])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_only_a_company_wide_grant_saves_it(): void
    {
        $unit = $this->unit('إدارة أ');
        $this->papersUser(scope: ScopeType::Unit, unitId: $unit->id);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.editable', false);
        $this->putJson(self::URL, ['requirements' => []])->assertForbidden()
            ->assertJsonPath('message', 'تعديل الأوراق المطلوبة يحتاج صلاحية على الشركة كلها.');
        $this->getJson("/api/hr/employees/{$this->employee->id}/required-papers")->assertForbidden();
    }

    public function test_a_hidden_type_is_not_told(): void
    {
        $this->requirePapers(EmployeeDocumentType::Passport, EmployeeDocumentType::Cv);
        $this->papersUser();

        $this->assertSame([6 => 'missing'], $this->states());
    }

    public function test_the_employee_sees_what_is_asked_of_them(): void
    {
        $this->requirePapers(EmployeeDocumentType::Passport);
        Sanctum::actingAs(User::factory()->create(['employee_id' => $this->employee->id, 'must_change_password' => false]));

        $this->getJson('/api/me/papers')->assertOk()
            ->assertJsonPath('data.required', [['type' => ['value' => 13, 'label' => 'جواز السفر'], 'state' => ['value' => 'missing', 'label' => 'ناقصة']]])
            ->assertJsonCount(9, 'data.types')
            ->assertJsonPath('data.types.0', ['value' => 1, 'label' => 'صورة الهوية - الوجه', 'needs_title' => false, 'one_copy' => true]);
    }
}
