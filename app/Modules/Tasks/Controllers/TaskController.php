<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Requests\CollaboratorSearchRequest;
use App\Modules\Tasks\Requests\ReasonRequest;
use App\Modules\Tasks\Requests\StoreTaskRequest;
use App\Modules\Tasks\Requests\TasksIndexRequest;
use App\Modules\Tasks\Requests\UpdateTaskRequest;
use App\Modules\Tasks\Resources\TaskResource;
use App\Modules\Tasks\Services\TaskAbilities;
use App\Modules\Tasks\Services\TaskCreation;
use App\Modules\Tasks\Services\TaskEditing;
use App\Modules\Tasks\Services\TaskPeople;
use App\Modules\Tasks\Services\TaskPresenter;
use App\Modules\Tasks\Services\TaskQueries;
use App\Modules\Tasks\Services\TaskWork;
use App\Shared\Traits\ApiRespond;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * Tasks (tasks design §13): the lists, creating, opening and the delete a
 * task allows before its assignee has seen it (T17).
 */
class TaskController extends Controller
{
    use ApiRespond;

    public const DELETE_AFTER_SEEN = 'اطّلع المنفّذ على المهمة؛ لا تُحذف بل تُلغى بسبب.';

    public function __construct(
        private readonly TaskQueries $queries,
        private readonly TaskPresenter $presenter,
        private readonly TaskAbilities $abilities,
    ) {}

    /** GET /api/tasks — what the caller may see, by view and filters. */
    public function index(TasksIndexRequest $request): JsonResponse
    {
        $page = $this->queries->index($request->user(), $request->validated(), $this->perPage($request));

        return $this->paginated(TaskResource::collection($page));
    }

    /** GET /api/tasks/assignable — whom the caller may give a task to. */
    public function assignable(Request $request, TaskPeople $people): JsonResponse
    {
        $me = $this->abilities->employeeOf($request->user());

        return $this->peoplePage(
            $people->assignable($me)->matchingPeople(['search' => (string) $request->query('search', '')]),
            $this->perPage($request, 50),
        );
    }

    /**
     * GET /api/tasks/collaborators/search — a unit's manager finds a
     * collaborator in any unit (Q18). Every word typed must match a part of
     * the name or the number, so «محمد العلي» finds him whatever is between.
     */
    public function searchCollaborators(CollaboratorSearchRequest $request, TaskPeople $people): JsonResponse
    {
        $me = $this->abilities->employeeOf($request->user());

        if ($people->unitOf($me) === null) {
            throw TaskException::forbidden();
        }

        $query = $people->collaborators($me);

        foreach (preg_split('/\s+/u', trim($request->validated('search'))) ?: [] as $word) {
            $query->matchingPeople(['search' => $word]);
        }

        return $this->peoplePage($query, $this->perPage($request, 20));
    }

    /**
     * People to choose from: name, number and unit, nothing else.
     *
     * @param  Builder<Employee>  $query
     */
    private function peoplePage(Builder $query, int $perPage): JsonResponse
    {
        $page = $query->with('department')->orderBy('first_name')->orderBy('id')->paginate($perPage);

        $page->setCollection($page->getCollection()->map(static fn (Employee $employee): array => [
            ...EmployeeStub::from($employee),
            'department' => $employee->department === null ? null : ['id' => $employee->department->id, 'name' => $employee->department->name],
        ]));

        return response()->json([
            'success' => true,
            'message' => 'تمت العملية بنجاح.',
            'data'    => $page->items(),
            'meta'    => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** POST /api/tasks — a manager gives a task. */
    public function store(StoreTaskRequest $request, TaskCreation $creation): JsonResponse
    {
        $task = $creation->create($request->user(), $request->validated(), $request->file('attachments', []));

        return $this->created($this->presenter->detail($task, $request->user()), 'تم إسناد المهمة.');
    }

    /**
     * GET /api/tasks/{task} — opened by its assignee for the first time, it
     * is seen: from then on it is cancelled, not deleted (T17).
     */
    public function show(Request $request, Task $task): JsonResponse
    {
        $user = $request->user();
        $this->presenter->assertVisible($task, $user);

        if ($task->seen_at === null && (int) $task->assignee_id === (int) $user->employee_id) {
            DB::transaction(static fn () => $task->markSeen($user));
        }

        return $this->success($this->presenter->detail($task, $user));
    }

    /** PATCH /api/tasks/{task} — the assigner, until done (T17). */
    public function update(UpdateTaskRequest $request, Task $task, TaskEditing $editing): JsonResponse
    {
        $task = $editing->update($task, $request->user(), $request->validated());

        return $this->success($this->presenter->detail($task, $request->user()), 'تم تعديل المهمة.');
    }

    /** POST /api/tasks/{task}/cancel — the assigner or المدير العام, with a reason. */
    public function cancel(ReasonRequest $request, Task $task, TaskEditing $editing): JsonResponse
    {
        $task = $editing->cancel($task, $request->user(), $request->validated('reason'));

        return $this->success($this->presenter->detail($task, $request->user()), 'تم إلغاء المهمة.');
    }

    /** POST /api/tasks/{task}/start — the assignee, from new. */
    public function start(Request $request, Task $task, TaskWork $work): JsonResponse
    {
        $task = $work->start($task, $request->user());

        return $this->success($this->presenter->detail($task, $request->user()), 'بدأ العمل على المهمة.');
    }

    /** DELETE /api/tasks/{task} — the assigner, before it is seen. */
    public function destroy(Request $request, Task $task): JsonResponse
    {
        $me = $this->abilities->employeeOf($request->user());

        if (! $this->abilities->isAssigner($task, $me)) {
            throw TaskException::forbidden();
        }

        $this->abilities->assertNotLocked($task);

        DB::transaction(static function () use ($task): void {
            $locked = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($locked->seen_at !== null) {
                throw new TaskException(self::DELETE_AFTER_SEEN);
            }

            $locked->delete();
        });

        return $this->success(message: 'تم حذف المهمة.');
    }
}
