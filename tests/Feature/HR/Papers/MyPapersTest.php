<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeePaperUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/** The employee's own file: what they read, send and withdraw (employee file design §5, §8). */
class MyPapersTest extends TestCase
{
    use PaperFixtures;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = Employee::factory()->create();
        Sanctum::actingAs(User::factory()->create(['employee_id' => $this->employee->id, 'must_change_password' => false]));
    }

    private function send(array $data): TestResponse
    {
        return $this->post('/api/me/papers/uploads', ['file' => $this->pdf(), ...$data], ['Accept' => 'application/json']);
    }

    public function test_what_is_sent_waits_and_is_not_on_the_record(): void
    {
        $id = $this->send(['type' => 13, 'issuer' => 'الهجرة والجوازات', 'expires_at' => '2031-04-02'])->assertCreated()
            ->assertJsonPath('message', 'أُرسلت الورقة إلى الموارد البشرية.')
            ->assertJsonPath('data.type', ['value' => 13, 'label' => 'جواز السفر'])
            ->assertJsonPath('data.title', 'جواز السفر')
            ->assertJsonPath('data.expires_at', '2031-04-02')
            ->assertJsonPath('data.status', ['value' => 1, 'label' => 'بانتظار المراجعة'])
            ->assertJsonPath('data.has_file', true)
            ->json('data.id');

        $this->assertDatabaseCount('employee_documents', 0);
        $this->getJson('/api/me/papers')->assertOk()
            ->assertJsonCount(0, 'data.papers')->assertJsonCount(1, 'data.uploads')->assertJsonPath('data.uploads.0.id', $id);
        $this->get("/api/me/papers/uploads/{$id}/file")->assertOk();
    }

    public function test_sending_a_one_copy_type_again_withdraws_the_one_waiting(): void
    {
        $first = EmployeePaperUpload::find($this->send(['type' => 6])->json('data.id'));
        $second = $this->send(['type' => 6])->assertCreated()->json('data.id');

        $this->assertSame([$second], $this->employee->paperUploads()->waiting()->pluck('id')->all());
        $this->assertSame(PaperUploadStatus::Withdrawn, $first->fresh()->status);
        $this->assertNull($first->fresh()->file_path);
        $this->assertCount(1, $this->filesOnDisk());
    }

    /** A full disk is not a paper sent, and costs nothing already there. */
    public function test_a_file_that_cannot_be_saved_changes_nothing(): void
    {
        $waiting = EmployeePaperUpload::find($this->send(['type' => 6])->json('data.id'));
        $current = $this->paper($this->employee, EmployeeDocumentType::Cv);
        Storage::set('local', Mockery::mock(Storage::disk('local'))->shouldReceive('putFileAs')->andReturn(false)->getMock());

        $this->send(['type' => 6])->assertStatus(500)->assertJsonPath('message', 'تعذّر حفظ الملف. حاول مرة أخرى.');
        $this->papersUser();
        $this->post("/api/hr/employees/{$this->employee->id}/filed-documents", ['type' => 6, 'file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertStatus(500);

        $this->assertSame(PaperUploadStatus::Waiting, $waiting->fresh()->status);
        $this->assertNull($current->fresh()->replaced_by_id);
        $this->assertDatabaseCount('employee_paper_uploads', 1);
        $this->assertDatabaseCount('employee_documents', 1);
        $this->assertCount(2, $this->filesOnDisk());
    }

    public function test_several_certificates_wait_together(): void
    {
        $this->send(['type' => 14, 'title' => 'محاسب'])->assertCreated();
        $this->send(['type' => 14, 'title' => 'مدقق'])->assertCreated();

        $this->assertSame(2, $this->employee->paperUploads()->waiting()->count());
    }

    public function test_a_company_paper_cannot_be_sent(): void
    {
        foreach ([5, 7, 9, 10, 11, 12] as $type) {
            $this->send(['type' => $type])->assertUnprocessable()->assertJsonValidationErrors('type');
        }
        $this->send(['type' => 15])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->assertSame([], $this->filesOnDisk());
    }

    public function test_no_more_than_twenty_wait(): void
    {
        foreach (range(1, 20) as $n) {
            $this->uploadOf($this->employee, EmployeeDocumentType::Other);
        }

        $this->send(['type' => 8, 'title' => 'x'])->assertUnprocessable()->assertJsonPath('message', 'لديك 20 ورقة بانتظار المراجعة.');
        $this->assertCount(20, $this->filesOnDisk());

        // One that replaces a waiting one adds nothing to them.
        $this->employee->paperUploads()->first()->update(['type' => EmployeeDocumentType::Cv]);
        $this->send(['type' => 6])->assertCreated();
        $this->assertSame(20, $this->employee->paperUploads()->waiting()->count());
    }

    public function test_withdrawing(): void
    {
        $id = $this->send(['type' => 6])->json('data.id');

        $this->postJson("/api/me/papers/uploads/{$id}/withdraw")->assertOk()->assertJsonPath('message', 'سُحبت الورقة.');
        $this->assertSame([], $this->filesOnDisk());
        $this->get("/api/me/papers/uploads/{$id}/file")->assertNotFound();
        $this->getJson('/api/me/papers')->assertJsonCount(0, 'data.uploads');
        $this->postJson("/api/me/papers/uploads/{$id}/withdraw")->assertConflict()->assertJsonPath('message', 'سبق البت في هذه الورقة.');

        $accepted = $this->uploadOf($this->employee, EmployeeDocumentType::Cv, ['status' => PaperUploadStatus::Accepted]);
        $this->postJson("/api/me/papers/uploads/{$accepted->id}/withdraw")->assertConflict();
        Storage::disk('local')->assertExists($accepted->file_path);
    }

    public function test_a_rejected_paper_shows_its_reason_for_thirty_days(): void
    {
        $rejected = fn (int $daysAgo) => $this->uploadOf($this->employee, EmployeeDocumentType::Cv, [
            'status' => PaperUploadStatus::Rejected, 'rejection_reason' => 'غير واضحة', 'decided_at' => now()->subDays($daysAgo),
        ]);
        $rejected(31);
        $recent = $rejected(29);

        $this->getJson('/api/me/papers')->assertOk()->assertJsonCount(1, 'data.uploads')
            ->assertJsonPath('data.uploads.0.id', $recent->id)->assertJsonPath('data.uploads.0.rejection_reason', 'غير واضحة');
    }

    public function test_another_persons_paper_is_not_found(): void
    {
        $other = Employee::factory()->create();
        $upload = $this->uploadOf($other, EmployeeDocumentType::Cv);
        $paper = $this->paper($other, EmployeeDocumentType::Cv);

        $this->get("/api/me/papers/uploads/{$upload->id}/file")->assertNotFound();
        $this->postJson("/api/me/papers/uploads/{$upload->id}/withdraw")->assertNotFound();
        $this->get("/api/me/papers/{$paper->id}/file")->assertNotFound();
        $this->assertSame(PaperUploadStatus::Waiting, $upload->fresh()->status);
    }

    /** No permission is asked: it is their own file, a warning and the pay papers included. */
    public function test_the_employee_reads_their_whole_file(): void
    {
        $papers = array_map(
            fn (EmployeeDocumentType $type) => $this->paper($this->employee, $type),
            [EmployeeDocumentType::Contract, EmployeeDocumentType::Passport, EmployeeDocumentType::Warning],
        );
        $this->paper($this->employee, EmployeeDocumentType::PersonalPhoto);
        $previous = $this->paper($this->employee, EmployeeDocumentType::Passport, ['replaced_by_id' => $papers[1]->id]);
        $removed = $this->paper($this->employee, EmployeeDocumentType::Other);
        $removed->delete();

        $ids = $this->getJson('/api/me/papers')->assertOk()->assertJsonMissingPath('data.papers.0.manageable')->json('data.papers.*.id');
        $this->assertEqualsCanonicalizing(array_column($papers, 'id'), $ids);

        foreach ($ids as $id) {
            $this->get("/api/me/papers/{$id}/file")->assertOk();
        }
        foreach ([$previous, $removed] as $hidden) {
            $this->get("/api/me/papers/{$hidden->id}/file")->assertNotFound();
        }
    }

    public function test_an_account_without_an_employee(): void
    {
        Sanctum::actingAs(User::factory()->create(['employee_id' => null, 'must_change_password' => false]));
        $expected = $this->getJson('/api/me/leave-balance')->status();

        $this->getJson('/api/me/papers')->assertStatus($expected);
        $this->send(['type' => 6])->assertStatus($expected);
    }
}
