<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Modules\HR\Models\JobTitle;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The employee file's tables (employee file design §9). */
class PaperTablesTest extends TestCase
{
    use RefreshDatabase;

    private function paper(array $extra = []): EmployeeDocument
    {
        return EmployeeDocument::create([
            'employee_id' => Employee::factory()->create()->id,
            'type'        => EmployeeDocumentType::Cv,
            'file_path'   => 'x.pdf',
            ...$extra,
        ]);
    }

    public function test_a_paper_is_current_until_another_replaces_it(): void
    {
        $old = $this->paper();
        $this->assertSame([$old->id], EmployeeDocument::query()->current()->pluck('id')->all());
        $this->assertNull($old->fresh()->issuer);

        $new = $this->paper(['employee_id' => $old->employee_id]);
        $old->update(['replaced_by_id' => $new->id]);

        $this->assertSame([$new->id], EmployeeDocument::query()->current()->pluck('id')->all());
        $this->assertSame([$old->id], $new->replaces()->pluck('id')->all());
    }

    public function test_which_papers_are_managed_here(): void
    {
        $this->assertTrue($this->paper()->isManageable());
        $this->assertFalse($this->paper(['type' => EmployeeDocumentType::PersonalPhoto])->isManageable());
        $this->assertFalse((new EmployeeDocument(['type' => EmployeeDocumentType::Other, 'document_id' => 1]))->isManageable());
    }

    public function test_an_upload_waits_first(): void
    {
        $employee = Employee::factory()->create();
        $upload = $employee->paperUploads()->create(['type' => EmployeeDocumentType::Passport, 'file_path' => 'p.pdf']);

        $this->assertSame(PaperUploadStatus::Waiting, $upload->fresh()->status);
        $this->assertSame([$upload->id], EmployeePaperUpload::query()->waiting()->pluck('id')->all());

        $upload->update(['status' => PaperUploadStatus::Rejected]);
        $this->assertSame(0, EmployeePaperUpload::query()->waiting()->count());
        $this->assertSame(
            ['بانتظار المراجعة', 'مقبولة', 'مرفوضة', 'مسحوبة'],
            array_map(static fn (PaperUploadStatus $status): string => $status->label(), PaperUploadStatus::cases()),
        );
    }

    public function test_a_type_is_required_once(): void
    {
        $line = EmployeePaperRequirement::create(['type' => EmployeeDocumentType::Passport, 'for_everyone' => false]);
        $title = JobTitle::create(['name' => 'سائق']);
        $line->jobTitles()->sync([$title->id]);
        $this->assertSame([$title->id], $line->jobTitles()->pluck('job_titles.id')->all());

        $this->expectException(QueryException::class);
        EmployeePaperRequirement::create(['type' => EmployeeDocumentType::Passport, 'for_everyone' => true]);
    }
}
