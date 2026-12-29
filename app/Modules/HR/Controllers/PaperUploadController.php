<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Exceptions\PaperException;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Modules\HR\Requests\AcceptPaperRequest;
use App\Modules\HR\Requests\PaperReasonRequest;
use App\Modules\HR\Requests\PaperUploadsIndexRequest;
use App\Modules\HR\Resources\FiledDocumentResource;
use App\Modules\HR\Resources\PaperUploadResource;
use App\Modules\HR\Services\PaperFiles;
use App\Modules\HR\Services\PaperUploads;
use App\Shared\Traits\ApiRespond;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HR's review of the papers employees send (employee file design §5).
 *
 * ENDPOINTS (module prefix /api/hr), all `hr.papers.manage`; those of one
 * upload also `can:review,upload`:
 *   GET  /api/hr/paper-uploads
 *   GET  /api/hr/paper-uploads/{upload}/file
 *   POST /api/hr/paper-uploads/{upload}/accept
 *   POST /api/hr/paper-uploads/{upload}/reject
 */
class PaperUploadController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly PaperUploads $uploads,
        private readonly PaperFiles $files,
    ) {}

    /** What waits for this reviewer, oldest first. */
    public function index(PaperUploadsIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $rows = $this->uploads->waitingFor($request->user())
            ->when($filters['type'] ?? null, fn (Builder $query, mixed $type) => $query->where('type', $type))
            ->when($filters['employee_id'] ?? null, fn (Builder $query, mixed $id) => $query->where('employee_id', $id))
            ->when($filters['department_id'] ?? null, fn (Builder $query, mixed $id) => $query
                ->whereHas('employee', fn (Builder $employee) => $employee->whereIn('department_id', Department::subtreeIds([(int) $id]))))
            ->with('employee.department')
            ->orderBy('created_at')->orderBy('id')
            ->paginate($this->perPage($request));

        return $this->paginated(data: PaperUploadResource::collection($rows), message: 'تم جلب الأوراق التي تنتظر المراجعة.');
    }

    /**
     * Only while it waits. Once accepted it is read from the record, under the
     * type HR gave it there: the type it was sent as is not the gate any more.
     */
    public function file(Request $request, EmployeePaperUpload $upload): StreamedResponse
    {
        $this->uploads->refuseReviewer($upload, $request->user());

        if ($upload->status !== PaperUploadStatus::Waiting) {
            throw PaperException::conflict(PaperUploads::DECIDED);
        }

        return $this->files->stream($upload->file_path, $upload->mime_type);
    }

    public function accept(AcceptPaperRequest $request, EmployeePaperUpload $upload): JsonResponse
    {
        $paper = $this->uploads->accept($upload, $request->details(), $request->user(), $request->replacesId());

        return $this->success(data: new FiledDocumentResource($paper), message: 'قُبلت الورقة وأُضيفت إلى الملف.');
    }

    public function reject(PaperReasonRequest $request, EmployeePaperUpload $upload): JsonResponse
    {
        $this->uploads->reject($upload, $request->validated('reason'), $request->user());

        return $this->success(message: 'رُفضت الورقة.');
    }
}
