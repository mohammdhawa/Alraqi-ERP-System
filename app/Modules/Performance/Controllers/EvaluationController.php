<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Requests\EvaluationFiltersRequest;
use App\Modules\Performance\Requests\EvaluationsIndexRequest;
use App\Modules\Performance\Requests\SubmitHrPartsRequest;
use App\Modules\Performance\Services\EvaluationLists;
use App\Modules\Performance\Services\EvaluationPresenter;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;

/** The caller's own lists of evaluations: empty for whoever has none, never refused. */
class EvaluationController extends Controller
{
    use ApiRespond;

    public function index(EvaluationsIndexRequest $request, EvaluationLists $lists): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $filters = $request->validated();
        $submitted = ($filters['state'] ?? 'open') === 'submitted';
        // No more than one submission of HR's page takes.
        $perPage = min(SubmitHrPartsRequest::MAX, $this->perPage($request, 25));

        $page = match ($filters['view']) {
            EvaluationsIndexRequest::HR_ENTRY    => $lists->hrEntry($user, $submitted, $filters, $perPage),
            EvaluationsIndexRequest::AWAITING_ME => $lists->awaiting($user, $filters, $perPage),
            EvaluationsIndexRequest::UNIT        => $lists->unit($user, $filters, $perPage),
            default                              => $lists->toEnter($user, $submitted, $filters, $perPage),
        };

        return $this->paginated(JsonResource::collection($page));
    }

    /** The filters an entry list may offer this caller (§23.8). */
    public function filters(EvaluationFiltersRequest $request, EvaluationLists $lists): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $cycleId = $request->validated('cycle_id');

        return $this->success($lists->filters($user, (string) $request->validated('view'), $cycleId === null ? null : (int) $cycleId));
    }

    public function show(Request $request, PerformanceEvaluation $evaluation, EvaluationPresenter $presenter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->success($presenter->for($evaluation, $user));
    }
}
