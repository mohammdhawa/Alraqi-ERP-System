<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Requests\EvaluationsIndexRequest;
use App\Modules\Performance\Requests\SubmitHrPartsRequest;
use App\Modules\Performance\Services\EvaluationLists;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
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

        $page = $filters['view'] === EvaluationsIndexRequest::HR_ENTRY
            ? $lists->hrEntry($user, $submitted, $filters, $perPage)
            : $lists->toEnter($user, $submitted, $filters, $perPage);

        return $this->paginated(JsonResource::collection($page));
    }
}
