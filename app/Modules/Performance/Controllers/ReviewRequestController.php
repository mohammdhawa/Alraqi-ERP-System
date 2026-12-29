<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\ReviewRequest;
use App\Modules\Performance\Requests\DecideReviewRequest;
use App\Modules\Performance\Requests\SendBackRequest;
use App\Modules\Performance\Services\ReviewRequests;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Deciding an employee's review request, and confirming it (evaluation design §11.3). Asking is `MyEvaluationController`'s. */
class ReviewRequestController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly ReviewRequests $requests) {}

    public function decide(DecideReviewRequest $request, PerformanceEvaluation $evaluation): JsonResponse
    {
        $decided = $this->requests->decide($evaluation, $this->user($request), $request->boolean('change'), $request->validated('reason'), $request->validated('scores') ?? []);

        return $this->answer($decided, 'تم تسجيل القرار.');
    }

    public function confirm(Request $request, PerformanceEvaluation $evaluation): JsonResponse
    {
        return $this->answer($this->requests->confirm($evaluation, $this->user($request)), 'تم إغلاق الطلب.');
    }

    public function sendBack(SendBackRequest $request, PerformanceEvaluation $evaluation): JsonResponse
    {
        return $this->answer($this->requests->sendBack($evaluation, $this->user($request), $request->validated('note')), 'أُعيد الطلب.');
    }

    private function answer(ReviewRequest $request, string $message): JsonResponse
    {
        return $this->success($this->requests->outcome($request), $message);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
