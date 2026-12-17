<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Requests\PlanTaskRequest;
use App\Modules\Performance\Services\ImprovementPlans;
use App\Modules\Tasks\Services\TaskPresenter;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;

/** Improvement plans (evaluation design §11.4). `ImprovementPlans` says whose each user sees. */
class PlanController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly ImprovementPlans $plans) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(
            ['state' => ['sometimes', 'nullable', 'in:open,empty,ended'], 'search' => ['sometimes', 'nullable', 'string', 'max:100']],
            attributes: ['state' => 'الحالة', 'search' => 'البحث'],
        );

        return $this->paginated(JsonResource::collection($this->plans->page($this->user($request), $filters, $this->perPage($request, 25))));
    }

    public function show(Request $request, ImprovementPlan $plan): JsonResponse
    {
        return $this->success($this->plans->show($plan, $this->user($request)));
    }

    public function storeTask(PlanTaskRequest $request, ImprovementPlan $plan, TaskPresenter $presenter): JsonResponse
    {
        $user = $this->user($request);
        $task = $this->plans->addTask($plan, $user, $request->validated(), $request->file('attachments', []));

        return $this->created($presenter->detail($task, $user), 'تم إسناد المهمة.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
