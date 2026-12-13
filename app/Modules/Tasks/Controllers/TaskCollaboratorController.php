<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Requests\CollaboratorsRequest;
use App\Modules\Tasks\Services\TaskEditing;
use App\Modules\Tasks\Services\TaskPresenter;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** A task's collaborators, kept by its assigner (tasks design §4, §5.4). */
class TaskCollaboratorController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly TaskEditing $editing,
        private readonly TaskPresenter $presenter,
    ) {}

    public function store(CollaboratorsRequest $request, Task $task): JsonResponse
    {
        $task = $this->editing->addCollaborators($task, $request->user(), $request->validated('employee_ids'));

        return $this->success($this->presenter->detail($task, $request->user()), 'تم تحديث المتعاونين.');
    }

    public function destroy(Request $request, Task $task, Employee $employee): JsonResponse
    {
        $task = $this->editing->removeCollaborator($task, $request->user(), $employee);

        return $this->success($this->presenter->detail($task, $request->user()), 'تم تحديث المتعاونين.');
    }
}
