<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSubmission;
use App\Modules\Tasks\Requests\ReasonRequest;
use App\Modules\Tasks\Requests\SubmitTaskRequest;
use App\Modules\Tasks\Services\TaskPresenter;
use App\Modules\Tasks\Services\TaskWork;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Handing a task in and deciding it (tasks design §6). */
class TaskSubmissionController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly TaskWork $work,
        private readonly TaskPresenter $presenter,
    ) {}

    public function store(SubmitTaskRequest $request, Task $task): JsonResponse
    {
        $this->work->submit($task, $request->user(), $request->validated('note'), $request->file('attachments', []));

        return $this->success($this->presenter->detail($task, $request->user()), 'تم رفع المهمة للمراجعة.');
    }

    public function accept(Request $request, Task $task, TaskSubmission $submission): JsonResponse
    {
        $task = $this->work->accept($task, $submission, $request->user());

        return $this->success($this->presenter->detail($task, $request->user()), 'تم اعتماد المهمة.');
    }

    public function return(ReasonRequest $request, Task $task, TaskSubmission $submission): JsonResponse
    {
        $task = $this->work->return($task, $submission, $request->user(), $request->validated('reason'));

        return $this->success($this->presenter->detail($task, $request->user()), 'تمت إعادة المهمة.');
    }
}
