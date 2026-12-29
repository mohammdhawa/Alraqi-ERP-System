<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Requests\AskReviewRequest;
use App\Modules\Performance\Services\MyEvaluations;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** The caller's own evaluations, under /api/me/evaluations (evaluation design §11.2). Self-scoped (C7). */
class MyEvaluationController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly MyEvaluations $evaluations) {}

    public function index(Request $request): JsonResponse
    {
        return $this->success($this->evaluations->all($this->user($request)));
    }

    public function show(Request $request, int $evaluation): JsonResponse
    {
        return $this->success($this->evaluations->one($this->user($request), $evaluation));
    }

    public function acknowledge(Request $request, int $evaluation): JsonResponse
    {
        return $this->success($this->evaluations->acknowledge($this->user($request), $evaluation), 'تم تسجيل اطلاعك.');
    }

    public function askReview(AskReviewRequest $request, int $evaluation): JsonResponse
    {
        return $this->success($this->evaluations->askReview($this->user($request), $evaluation, $request->validated('reason')), 'وصل طلبك.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
