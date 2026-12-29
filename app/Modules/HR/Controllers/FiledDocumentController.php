<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Requests\PaperReasonRequest;
use App\Modules\HR\Requests\StorePaperRequest;
use App\Modules\HR\Requests\UpdatePaperRequest;
use App\Modules\HR\Resources\FiledDocumentResource;
use App\Modules\HR\Services\EmployeePapers;
use App\Modules\HR\Services\PaperFiles;
use App\Modules\HR\Support\PaperReach;
use App\Shared\Support\OutOfScope;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * FiledDocumentController — the papers on an employee's record (documents to
 * employees, "The filed list"; employee file design §4).
 *
 * ENDPOINTS (module prefix /api/hr):
 *   GET    /api/hr/employees/{employee}/filed-documents
 *   GET    /api/hr/employees/{employee}/filed-documents/{document}/file
 *   POST   /api/hr/employees/{employee}/filed-documents
 *   PATCH  /api/hr/employees/{employee}/filed-documents/{document}
 *   DELETE /api/hr/employees/{employee}/filed-documents/{document}
 *
 * READING HAS THE RECORD'S OWN RULES: `can:view,employee` on the route is the
 * row scope. On top of it the pay papers and the identity papers read only for
 * a caller whose `hr.employees.viewSalary` / `viewIdentity` grant reaches the
 * employee (`PaperReach`) — the rule `EmployeeResource` applies to the fields.
 * The list leaves those rows out; their files answer 403, whatever the id
 * guessed. A paper another replaced is for those who manage papers. Another
 * employee's row is a 404 (scoped binding).
 *
 * WRITING is `hr.papers.manage` over the employee, and `EmployeePapers`'s rules.
 */
class FiledDocumentController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly EmployeePapers $papers,
        private readonly PaperFiles $files,
    ) {}

    /** The current papers, newest first; `?previous=1` the ones they replaced. */
    public function index(Request $request, Employee $employee): JsonResponse
    {
        $previous = $request->boolean('previous');

        if ($previous) {
            Gate::authorize('managePapers', $employee);
        }

        $rows = PaperReach::readable(EmployeeDocument::query(), $request->user())
            ->whereBelongsTo($employee)
            ->when($previous, fn ($query) => $query->whereNotNull('replaced_by_id'), fn ($query) => $query->current())
            ->with('document')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->paginated(
            data: FiledDocumentResource::collection($rows),
            message: 'تم جلب وثائق الموظف.',
        );
    }

    /** The file, streamed inline and never cached. */
    public function file(Request $request, Employee $employee, EmployeeDocument $document): StreamedResponse
    {
        if (! PaperReach::mayRead($request->user(), $document->type, $employee)) {
            OutOfScope::deny('لا تملك صلاحية الاطلاع على هذه الوثيقة.')->authorize();
        }

        if ($document->replaced_by_id !== null) {
            Gate::authorize('managePapers', $employee);
        }

        return $this->files->stream($document->file_path, $document->mime_type);
    }

    public function store(StorePaperRequest $request, Employee $employee): JsonResponse
    {
        $paper = $this->papers->add($employee, $request->details(), $request->file('file'), $request->user(), $request->replacesId());

        return $this->created(data: new FiledDocumentResource($paper), message: 'تمت إضافة الورقة.');
    }

    public function update(UpdatePaperRequest $request, Employee $employee, EmployeeDocument $document): JsonResponse
    {
        $paper = $this->papers->correct($document, $request->details(), $request->user());

        return $this->success(data: new FiledDocumentResource($paper), message: 'تم حفظ التعديل.');
    }

    public function destroy(PaperReasonRequest $request, Employee $employee, EmployeeDocument $document): JsonResponse
    {
        $this->papers->remove($document, $request->validated('reason'), $request->user());

        return $this->success(message: 'أُزيلت الورقة من الملف.');
    }
}
