<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskExtension;
use App\Modules\Tasks\Requests\DecideExtensionRequest;
use App\Modules\Tasks\Requests\RequestExtensionRequest;
use App\Modules\Tasks\Services\TaskExtensions;
use App\Modules\Tasks\Services\TaskPresenter;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/** Asking for more time and answering (tasks design §6, T10). */
class TaskExtensionController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly TaskExtensions $extensions,
        private readonly TaskPresenter $presenter,
    ) {}

    public function store(RequestExtensionRequest $request, Task $task): JsonResponse
    {
        $this->extensions->request($task, $request->user(), $request->validated('requested_due_date'), $request->validated('reason'));

        return $this->success($this->presenter->detail($task, $request->user()), 'تم إرسال طلب التمديد.');
    }

    public function approve(DecideExtensionRequest $request, Task $task, TaskExtension $extension): JsonResponse
    {
        $task = $this->extensions->approve($task, $extension, $request->user(), $request->validated('note'));

        return $this->success($this->presenter->detail($task, $request->user()), 'تمت الموافقة على التمديد.');
    }

    public function reject(DecideExtensionRequest $request, Task $task, TaskExtension $extension): JsonResponse
    {
        $task = $this->extensions->reject($task, $extension, $request->user(), $request->validated('note'));

        return $this->success($this->presenter->detail($task, $request->user()), 'تم رفض التمديد.');
    }
}
