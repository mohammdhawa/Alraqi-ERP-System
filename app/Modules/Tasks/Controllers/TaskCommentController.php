<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Requests\CommentRequest;
use App\Modules\Tasks\Resources\TaskCommentResource;
use App\Modules\Tasks\Services\TaskComments;
use App\Modules\Tasks\Services\TaskPresenter;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** A task's thread (tasks design §5.5): never edited, never deleted. */
class TaskCommentController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly TaskPresenter $presenter) {}

    /** GET /api/tasks/{task}/comments — anyone who sees the task, oldest first. */
    public function index(Request $request, Task $task): JsonResponse
    {
        $this->presenter->assertVisible($task, $request->user());

        $page = $task->comments()->with(['author', 'attachments'])->paginate($this->perPage($request, 50));

        return $this->paginated(TaskCommentResource::collection($page));
    }

    /** POST /api/tasks/{task}/comments — a party of the task. */
    public function store(CommentRequest $request, Task $task, TaskComments $comments): JsonResponse
    {
        $comment = $comments->post($task, $request->user(), $request->validated('body'), $request->file('attachments', []));

        return $this->created(new TaskCommentResource($comment->load(['author', 'attachments'])), 'تمت إضافة التعليق.');
    }
}
