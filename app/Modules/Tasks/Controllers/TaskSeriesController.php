<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\Tasks\Models\TaskSeries;
use App\Modules\Tasks\Requests\SeriesIndexRequest;
use App\Modules\Tasks\Requests\StoreSeriesRequest;
use App\Modules\Tasks\Requests\TaskAttachmentRules;
use App\Modules\Tasks\Requests\UpdateSeriesRequest;
use App\Modules\Tasks\Resources\TaskSeriesResource;
use App\Modules\Tasks\Services\TaskSeriesService;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Recurring tasks (tasks design §8, §13): the list, setting one up, opening,
 * editing, stopping, and its files.
 */
class TaskSeriesController extends Controller
{
    use ApiRespond;

    public const FILES_UPDATED = 'تم تحديث مرفقات المهمة المتكررة.';

    public function __construct(private readonly TaskSeriesService $series) {}

    /** GET /api/tasks/series */
    public function index(SeriesIndexRequest $request): JsonResponse
    {
        $page = $this->series->index($request->user(), $request->validated(), $this->perPage($request));

        return $this->paginated(TaskSeriesResource::collection($page));
    }

    /** POST /api/tasks/series — a unit's manager, for someone they may assign. */
    public function store(StoreSeriesRequest $request): JsonResponse
    {
        $series = $this->series->create($request->user(), $request->validated(), $request->file('attachments', []));

        return $this->created($this->present($series, $request), 'تم إنشاء المهمة المتكررة.');
    }

    /** GET /api/tasks/series/{series} */
    public function show(Request $request, TaskSeries $series): JsonResponse
    {
        $this->series->assertVisible($series, $request->user());

        return $this->success($this->present($series, $request));
    }

    /** PATCH /api/tasks/series/{series} — the assigner, while not stopped. */
    public function update(UpdateSeriesRequest $request, TaskSeries $series): JsonResponse
    {
        $series = $this->series->update($series, $request->user(), $request->validated());

        return $this->success($this->present($series, $request), 'تم تعديل المهمة المتكررة.');
    }

    /** POST /api/tasks/series/{series}/stop — the assigner or المدير العام. */
    public function stop(Request $request, TaskSeries $series): JsonResponse
    {
        $series = $this->series->stop($series, $request->user());

        return $this->success($this->present($series, $request), 'تم إيقاف المهمة المتكررة.');
    }

    /** POST /api/tasks/series/{series}/attachments — the assigner. */
    public function addFiles(Request $request, TaskSeries $series): JsonResponse
    {
        $request->validate(
            ['attachments' => ['required', ...array_slice(TaskAttachmentRules::rules()['attachments'], 2)], 'attachments.*' => TaskAttachmentRules::rules()['attachments.*']],
            ['attachments.required' => TaskAttachmentRules::MESSAGE, ...TaskAttachmentRules::messages()],
        );

        $series = $this->series->addFiles($series, $request->user(), $request->file('attachments', []));

        return $this->success($this->present($series, $request), self::FILES_UPDATED);
    }

    /** DELETE /api/tasks/series/{series}/attachments/{attachment} — the assigner. */
    public function removeFile(Request $request, TaskSeries $series, Attachment $attachment): JsonResponse
    {
        $series = $this->series->removeFile($series, $request->user(), $attachment);

        return $this->success($this->present($series, $request), self::FILES_UPDATED);
    }

    /** GET /api/tasks/series/{series}/attachments/{attachment} — anyone who sees it. */
    public function file(Request $request, TaskSeries $series, Attachment $attachment, AttachmentStore $store): StreamedResponse
    {
        $this->series->assertVisible($series, $request->user());
        abort_unless($this->series->owns($series, $attachment), 404);

        return $store->stream($attachment);
    }

    private function present(TaskSeries $series, Request $request): TaskSeriesResource
    {
        return new TaskSeriesResource($this->series->detail($series, $request->user()));
    }
}
