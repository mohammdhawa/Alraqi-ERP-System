<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceNote;
use App\Modules\Performance\Requests\NoteRequest;
use App\Modules\Performance\Requests\NotesIndexRequest;
use App\Modules\Performance\Resources\NoteResource;
use App\Modules\Performance\Services\PerformanceNotes;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Managers' notes (evaluation design §11.1): written and read, never edited or deleted. */
class NoteController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly PerformanceNotes $notes) {}

    public function index(NotesIndexRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $query = $this->notes->readable($this->employee($request->validated('employee_id')), $user);
        $quarter = $request->quarter();

        if ($quarter !== null) {
            PerformanceNotes::within($query, $quarter);
        }

        return $this->paginated(NoteResource::collection($query->paginate($this->perPage($request, 25))));
    }

    public function store(NoteRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $note = $this->notes->write(
            $this->employee($request->validated('employee_id')),
            $user,
            $request->validated('body'),
            $request->validated('noted_on'),
            $request->file('attachments') ?? [],
        );

        return $this->created(new NoteResource($note), 'تم حفظ الملاحظة.');
    }

    /** A file of this note; any other is not found. */
    public function attachment(Request $request, PerformanceNote $note, Attachment $attachment, AttachmentStore $store): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->notes->mayRead($note, $user)) {
            throw PerformanceException::forbidden(PerformanceNotes::CANNOT_READ);
        }
        abort_unless($attachment->attachable_type === $note->getMorphClass() && (int) $attachment->attachable_id === (int) $note->id, 404);

        return $store->stream($attachment);
    }

    /** Whoever left since included: the quarter they worked is still evaluated. */
    private function employee(mixed $id): Employee
    {
        return Employee::withTrashed()->findOrFail((int) $id);
    }
}
