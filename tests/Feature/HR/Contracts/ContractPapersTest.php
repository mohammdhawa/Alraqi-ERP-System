<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Services\EmployeePapers;
use App\Modules\HR\Services\PaperReminders;
use App\Modules\HR\Support\PaperDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** What contracts change on the papers' side (contracts design §4.3). */
class ContractPapersTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    private Employee $employee;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = $this->contracted();
        $this->hr = $this->papersUser(['hr.employees.viewSalary']);
    }

    private function url(string $rest = ''): string
    {
        return "/api/hr/employees/{$this->employee->id}/filed-documents{$rest}";
    }

    public function test_a_contract_follows_its_copy(): void
    {
        $papers = app(EmployeePapers::class);
        $details = new PaperDetails(EmployeeDocumentType::Contract, null, null, null, null);
        $first = $papers->add($this->employee, $details, $this->pdf(), $this->hr);
        $other = $papers->add($this->employee, $details, $this->pdf(), $this->hr);
        $contract = $this->contractOf($this->employee, $this->day(-10), $this->day(300), ['employee_document_id' => $first->id]);
        $older = $this->contractOf($this->employee, $this->day(-300), $this->day(-20), ['employee_document_id' => $other->id]);

        $second = $papers->add($this->employee, $details, $this->pdf(), $this->hr, $first->id);
        $this->assertSame($second->id, $contract->fresh()->copy->id);

        $papers->remove($second, 'أُضيفت بالخطأ', $this->hr);
        $this->assertSame($first->id, $contract->fresh()->copy->id);

        $papers->remove($first->fresh(), 'أُضيفت بالخطأ', $this->hr);
        $this->assertNull($contract->fresh()->copy);
        $this->assertSame($other->id, $older->fresh()->copy->id);
    }

    public function test_a_contract_paper_takes_no_expiry_date(): void
    {
        $this->post($this->url(), ['type' => 7, 'file' => $this->pdf(), 'expires_at' => $this->day(90)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.expires_at.0', 'تاريخ نهاية العقد يُسجَّل في العقود، لا على الورقة.');
        $this->post($this->url(), ['type' => 7, 'file' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_a_paper_corrected_to_a_contract_loses_its_date(): void
    {
        $paper = $this->paper($this->employee, EmployeeDocumentType::Other, ['expires_at' => $this->day(90)]);

        $this->patchJson($this->url("/{$paper->id}"), ['type' => 7])->assertOk();
        $this->assertSame([EmployeeDocumentType::Contract, null], [$paper->fresh()->type, $paper->fresh()->expires_at]);

        $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Other, ['expires_at' => $this->day(90)]);
        $this->postJson("/api/hr/paper-uploads/{$upload->id}/accept", ['type' => 7])->assertOk();
        $this->assertSame(0, $this->employee->documents()->whereNotNull('expires_at')->count());
    }

    /** Dates typed on contracts before this are left in place and mean nothing. */
    public function test_an_old_date_on_a_contract_paper_is_ignored(): void
    {
        $paper = $this->paper($this->employee, EmployeeDocumentType::Contract, ['expires_at' => $this->day(-1)]);
        $this->requirePapers(EmployeeDocumentType::Contract);

        $this->assertNull($paper->expiryOn($this->day()));
        $this->assertSame([], array_values(array_filter(
            $this->getJson('/api/hr/paper-status')->assertOk()->json('data'),
            fn (array $row): bool => $row['employee']['id'] === $this->employee->id,
        )));
        app(PaperReminders::class)->run($this->day());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_a_linked_papers_type_stays(): void
    {
        $paper = $this->paper($this->employee, EmployeeDocumentType::Contract);
        $contract = $this->contractOf($this->employee, $this->day(-10), $this->day(300), ['employee_document_id' => $paper->id]);

        $this->patchJson($this->url("/{$paper->id}"), ['type' => 9])->assertUnprocessable()
            ->assertJsonPath('errors.type.0', 'هذه نسخة عقد مسجَّل. غيّر نسخة العقد أولاً.');
        $this->patchJson($this->url("/{$paper->id}"), ['issuer' => 'الإدارة'])->assertOk();

        $contract->delete();
        $this->patchJson($this->url("/{$paper->id}"), ['type' => 9])->assertOk();
    }
}
