<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Services\NotificationService;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** The signed copy of a contract (contracts design §4.3). */
class ContractCopyTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = $this->contracted();
    }

    private function record(array $data = []): TestResponse
    {
        return $this->post($this->url(), ['kind' => 1, 'starts_on' => $this->day(-10), 'ends_on' => $this->day(80), ...$data], ['Accept' => 'application/json']);
    }

    private function url(string $rest = ''): string
    {
        return "/api/hr/employees/{$this->employee->id}/contracts{$rest}";
    }

    public function test_a_scan_becomes_a_paper(): void
    {
        $user = $this->contractsUser(['hr.employees.viewSalary']);

        $copy = $this->record(['file' => $this->pdf('عقد.pdf')])->assertCreated()
            ->assertJsonPath('data.has_copy', true)
            ->assertJsonPath('data.copy.original_name', 'عقد.pdf')
            ->json('data.copy.id');

        $paper = $this->employee->documents()->sole();
        $this->assertSame([$copy, EmployeeDocumentType::Contract, $user->id], [$paper->id, $paper->type, $paper->uploaded_by]);
        $this->assertSame([$paper->file_path], $this->filesOnDisk());
        $this->get("/api/hr/employees/{$this->employee->id}/filed-documents/{$copy}/file")->assertOk();
    }

    /** The renewal is recorded by then: a message that fails takes neither it nor its scan back. */
    public function test_a_failed_message_keeps_the_scan(): void
    {
        $this->contractOf($this->employee, $this->day(-80), $this->day(10), ['notified_30_at' => now()]);
        $this->contractsUser(['hr.employees.viewSalary']);
        $this->partialMock(NotificationService::class, static fn ($mock) => $mock->shouldReceive('sendToUsers')->once()->andThrow(new RuntimeException('hiccup')));

        $this->record(['starts_on' => $this->day(10), 'ends_on' => $this->day(100), 'file' => $this->pdf()])->assertCreated();

        $this->assertSame([$this->employee->documents()->sole()->file_path], $this->filesOnDisk());
    }

    public function test_a_paper_on_the_record_is_linked(): void
    {
        $this->contractsUser(['hr.employees.viewSalary']);
        $signed = $this->paper($this->employee, EmployeeDocumentType::Contract, ['document_id' => $this->sentTo($this->employee, EmployeeDocumentType::Contract, DocumentStatus::Signed)->id]);
        $refused = $this->paper($this->employee, EmployeeDocumentType::Contract, ['document_id' => $this->sentTo($this->employee, EmployeeDocumentType::Contract, DocumentStatus::Refused)->id]);
        $replaced = $this->paper($this->employee, EmployeeDocumentType::Contract, ['replaced_by_id' => $signed->id]);
        $taken = $this->paper($this->employee, EmployeeDocumentType::Contract);
        $this->contractOf($this->employee, $this->day(-300), $this->day(-200), ['employee_document_id' => $taken->id]);
        $of = fn (Employee $employee, EmployeeDocumentType $type): int => $this->paper($employee, $type)->id;

        $wrong = [
            $refused->id, $replaced->id, $taken->id, 999999,
            $of($this->contracted(), EmployeeDocumentType::Contract), $of($this->employee, EmployeeDocumentType::Warning),
        ];
        foreach ($wrong as $id) {
            $this->record(['employee_document_id' => $id])->assertUnprocessable()->assertJsonValidationErrors('employee_document_id');
        }

        $this->assertSame([$signed->id], array_column($this->getJson($this->url())->json('data.copies'), 'id'));
        $this->record(['employee_document_id' => $signed->id])->assertCreated()->assertJsonPath('data.copy.id', $signed->id);
        $this->getJson($this->url())->assertJsonPath('data.copies', []);
        $this->assertSame(2, $this->employee->contracts()->count());
    }

    public function test_a_file_or_a_paper_not_both(): void
    {
        $this->contractsUser(['hr.employees.viewSalary']);
        $paper = $this->paper($this->employee, EmployeeDocumentType::Contract);

        $this->record(['file' => $this->pdf(), 'employee_document_id' => $paper->id])->assertUnprocessable()->assertJsonValidationErrors('employee_document_id');
        $this->record(['file' => $this->pdf('عقد.pdf', 10241)])->assertUnprocessable()->assertJsonValidationErrors('file');
        $id = $this->record()->assertCreated()->json('data.id');
        $this->postJson($this->url("/{$id}/copy"), [])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertCount(1, $this->filesOnDisk());
    }

    public function test_a_copy_comes_later_and_may_change(): void
    {
        $this->contractsUser(['hr.employees.viewSalary']);
        $paper = $this->paper($this->employee, EmployeeDocumentType::Contract);
        $id = $this->record()->assertCreated()->json('data.id');

        $this->postJson($this->url("/{$id}/copy"), ['employee_document_id' => $paper->id])->assertOk()
            ->assertJsonPath('message', 'أُرفقت نسخة العقد.')->assertJsonPath('data.copy.id', $paper->id);

        $scan = $this->post($this->url("/{$id}/copy"), ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertOk()->json('data.copy.id');
        $this->assertNotSame($paper->id, $scan);
        $this->assertSame([$paper->id], array_column($this->getJson($this->url())->json('data.copies'), 'id')); // it stands on the record, free again
    }

    public function test_a_copy_needs_the_salary_reach(): void
    {
        $this->contractsUser();
        $paper = $this->paper($this->employee, EmployeeDocumentType::Contract);
        $refusal = 'لا تملك صلاحية على هذا النوع من الأوراق.';

        $this->record(['file' => $this->pdf()])->assertForbidden()->assertJsonPath('message', $refusal);
        $this->record(['employee_document_id' => $paper->id])->assertForbidden()->assertJsonPath('message', $refusal);
        $this->assertSame(0, $this->employee->contracts()->count());

        $id = $this->record()->assertCreated()->json('data.id');
        $this->postJson($this->url("/{$id}/copy"), ['file' => $this->pdf()])->assertForbidden()->assertJsonPath('message', $refusal);
        $this->assertCount(1, $this->filesOnDisk());

        // That there is one is said; which it is, is not.
        EmployeeContract::find($id)->update(['employee_document_id' => $paper->id]);
        $data = $this->getJson($this->url())->assertJsonPath('data.contracts.0.has_copy', true)->json('data');
        $this->assertArrayNotHasKey('copy', $data['contracts'][0]);
        $this->assertArrayNotHasKey('copies', $data);
    }

    public function test_a_failed_save_leaves_nothing(): void
    {
        $this->contractsUser(['hr.employees.viewSalary']);
        EmployeeContract::creating(static fn () => throw new RuntimeException('x'));

        $this->record(['file' => $this->pdf()])->assertServerError();

        $this->assertSame([0, 0, []], [$this->employee->contracts()->count(), $this->employee->documents()->count(), $this->filesOnDisk()]);
    }

    public function test_a_refused_contract_leaves_no_file(): void
    {
        $this->contractsUser(['hr.employees.viewSalary']);
        $this->contractOf($this->employee, $this->day(-10), $this->day(80));

        $this->record(['file' => $this->pdf()])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        $this->assertSame([0, []], [$this->employee->documents()->count(), $this->filesOnDisk()]);
    }

    public function test_removal_keeps_the_paper(): void
    {
        $this->contractsUser(['hr.employees.viewSalary']);
        $data = $this->record(['file' => $this->pdf()])->assertCreated()->json('data');

        $this->deleteJson($this->url("/{$data['id']}"), ['reason' => 'أُدخل بالخطأ'])->assertOk();

        $this->assertSame([$data['copy']['id']], array_column($this->getJson($this->url())->json('data.copies'), 'id'));
    }
}
