<?php

declare(strict_types=1);

namespace App\Modules\Me\Controllers;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Modules\HR\Resources\FiledDocumentResource;
use App\Modules\HR\Resources\PaperUploadResource;
use App\Modules\HR\Resources\RequiredPaperResource;
use App\Modules\HR\Services\PaperFiles;
use App\Modules\HR\Services\PaperUploads;
use App\Modules\HR\Services\RequiredPapers;
use App\Modules\Me\Requests\SendPaperRequest;
use App\Modules\Me\Services\SelfEmployee;
use App\Shared\Traits\ApiRespond;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The caller's own papers, «أوراقي» (employee file design §5, §8, §11.2).
 *
 * ENDPOINTS (module prefix /api/me):
 *   GET  /api/me/papers
 *   GET  /api/me/papers/{document}/file
 *   POST /api/me/papers/uploads
 *   GET  /api/me/papers/uploads/{upload}/file
 *   POST /api/me/papers/uploads/{upload}/withdraw
 *
 * No gate is asked for: the pay and identity papers are the caller's own.
 */
class MyPapersController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly SelfEmployee $self,
        private readonly PaperUploads $uploads,
        private readonly PaperFiles $files,
        private readonly RequiredPapers $required,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $employee = $this->self->of($request->user());
        $papers = $this->current($employee)->with('document')->orderByDesc('issued_at')->orderByDesc('id')->get();
        $uploads = $employee->paperUploads()
            ->where(fn (Builder $shown) => $shown->waiting()->orWhere(fn (Builder $rejected) => $rejected
                ->where('status', PaperUploadStatus::Rejected)
                ->where('decided_at', '>', now()->subDays(PaperUploads::KEEP_REJECTED_DAYS))))
            ->orderByDesc('id')->get();

        return $this->success(data: [
            'papers'  => $papers->map(static fn (EmployeeDocument $paper): array => (new FiledDocumentResource($paper))->forOwner())->all(),
            'uploads'  => PaperUploadResource::collection($uploads),
            'required' => RequiredPaperResource::list($this->required->statesOf($employee->newCollection([$employee]))[$employee->getKey()]),
            'types'    => array_map(static fn (EmployeeDocumentType $type): array => $type->describe(), EmployeeDocumentType::fromEmployee()),
        ], message: 'تم جلب أوراقك.');
    }

    public function file(Request $request, int $document): StreamedResponse
    {
        $paper = $this->current($this->self->of($request->user()))->findOrFail($document);

        return $this->files->stream($paper->file_path, $paper->mime_type);
    }

    public function send(SendPaperRequest $request): JsonResponse
    {
        $employee = $this->self->of($request->user());
        $upload = $this->uploads->send($employee, $request->details(), $request->file('file'), $request->user());

        return $this->created(data: new PaperUploadResource($upload), message: 'أُرسلت الورقة إلى الموارد البشرية.');
    }

    public function uploadFile(Request $request, int $upload): StreamedResponse
    {
        $sent = $this->sent($request, $upload);

        return $this->files->stream($sent->file_path, $sent->mime_type);
    }

    public function withdraw(Request $request, int $upload): JsonResponse
    {
        $this->uploads->withdraw($this->sent($request, $upload));

        return $this->success(message: 'سُحبت الورقة.');
    }

    /** @return Builder<EmployeeDocument> on their record now; the photo has its own endpoint */
    private function current(Employee $employee): Builder
    {
        return EmployeeDocument::query()->current()->whereBelongsTo($employee)
            ->where('type', '!=', EmployeeDocumentType::PersonalPhoto);
    }

    private function sent(Request $request, int $upload): EmployeePaperUpload
    {
        return $this->self->of($request->user())->paperUploads()->findOrFail($upload);
    }
}
