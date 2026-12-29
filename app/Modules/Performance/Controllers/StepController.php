<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Requests\PassRequest;
use App\Modules\Performance\Requests\ReopenRequest;
use App\Modules\Performance\Requests\ReturnRequest;
use App\Modules\Performance\Services\EvaluationRoute;
use App\Modules\Performance\Services\Reopening;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/** The steps after entry (evaluation design §9.4), each by whoever holds it. */
class StepController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly EvaluationRoute $route) {}

    public function pass(PassRequest $request, PerformanceEvaluation $evaluation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->state($this->route->pass($evaluation, $user, $request->validated('reason')), 'تم اعتماد الخطوة.');
    }

    public function return(ReturnRequest $request, PerformanceEvaluation $evaluation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->state($this->route->returnParts($evaluation, $user, $request->parts(), $request->validated('reason')), 'أُعيد التقييم.');
    }

    /** A settled one, with a reason: `Reopening` says by whom. */
    public function reopen(ReopenRequest $request, PerformanceEvaluation $evaluation, Reopening $reopening): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->state($reopening->reopen($evaluation, $user, $request->validated('reason')), 'أُعيد فتح التقييم.');
    }

    private function state(PerformanceEvaluation $evaluation, string $message): JsonResponse
    {
        return $this->success(['id' => $evaluation->id, 'status' => $evaluation->status->value, 'status_label' => $evaluation->status->label()], $message);
    }
}
