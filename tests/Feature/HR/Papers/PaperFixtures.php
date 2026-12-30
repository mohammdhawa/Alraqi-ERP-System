<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Enums\DocumentKind;
use App\Modules\Documents\Enums\DocumentOrigin;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\Documents\Models\Document;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\HR\Models\EmployeePaperUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** What the employee file's tests share. */
trait PaperFixtures
{
    /** An HR account of an employee's own, acting, with the papers permission and any more. */
    protected function papersUser(array $extra = [], ScopeType $scope = ScopeType::Company, ?int $unitId = null, ?Employee $employee = null): User
    {
        return $this->actingAsScopedUser(
            ['hr.employees.view', 'hr.papers.manage', ...$extra],
            $scope,
            $unitId,
            ($employee ?? Employee::factory()->create())->id,
        );
    }

    protected function unit(string $name): Department
    {
        $root = Department::query()->where('level', 1)->first()
            ?? Department::create(['name' => 'الإدارة العامة', 'level' => 1]);

        return Department::create(['name' => $name, 'level' => 2, 'parent_id' => $root->id, 'sector' => 1]);
    }

    protected function pdf(string $name = 'ورقة.pdf', int $kilobytes = 100): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
    }

    protected function paper(Employee $employee, EmployeeDocumentType $type, array $extra = []): EmployeeDocument
    {
        return EmployeeDocument::create([
            'employee_id' => $employee->id,
            'type'        => $type,
            'title'       => $type->label(),
            'file_path'   => $this->stored($employee),
            'mime_type'   => 'application/pdf',
            ...$extra,
        ]);
    }

    protected function uploadOf(Employee $employee, EmployeeDocumentType $type, array $extra = []): EmployeePaperUpload
    {
        return EmployeePaperUpload::create([
            'employee_id' => $employee->id,
            'type'        => $type,
            'title'       => $type->label(),
            'file_path'   => $this->stored($employee),
            'mime_type'   => 'application/pdf',
            ...$extra,
        ])->refresh();
    }

    /** A document sent to this employee, to stand behind the paper it filed. */
    protected function sentTo(Employee $employee, EmployeeDocumentType $type, DocumentStatus $status): Document
    {
        $sender = Employee::factory()->create();
        $unit = $this->unit('وحدة '.uniqid());

        return Document::create([
            'kind' => DocumentKind::ToEmployee, 'origin' => DocumentOrigin::Uploaded, 'title' => $type->label(),
            'creator_id' => $sender->id, 'creator_unit_id' => $unit->id, 'register_unit_id' => $unit->id,
            'created_by' => User::factory()->create(['employee_id' => $sender->id])->id,
            'status' => $status, 'recipient_id' => $employee->id, 'filing_type' => $type,
            'sent_at' => now(), 'folder' => 'f-'.uniqid(), 'original_path' => 'documents/x/original.pdf',
        ]);
    }

    /** HR requires these of everyone. */
    protected function requirePapers(EmployeeDocumentType ...$types): void
    {
        foreach ($types as $type) {
            EmployeePaperRequirement::create(['type' => $type, 'for_everyone' => true]);
        }
    }

    private function stored(Employee $employee): string
    {
        $path = "employee-documents/{$employee->id}/".uniqid().'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4');

        return $path;
    }

    protected function day(int $fromToday = 0): string
    {
        return Carbon::parse(app(AttendanceCalendar::class)->today())->addDays($fromToday)->toDateString();
    }

    /** @return list<string> */
    protected function filesOnDisk(): array
    {
        return Storage::disk('local')->allFiles('employee-documents');
    }
}
