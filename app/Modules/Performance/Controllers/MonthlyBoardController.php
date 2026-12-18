<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Requests\MonthlyBoardRequest;
use App\Modules\Performance\Services\Reports\MonthlyBoard;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/** The monthly board (evaluation design §13, P16): figures, no scores. `ReportReach` says whose. */
class MonthlyBoardController extends Controller
{
    use ApiRespond;

    public function __invoke(MonthlyBoardRequest $request, MonthlyBoard $board): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $filters = array_filter($request->safe()->only(['department_id', 'employee_id']), static fn (mixed $value): bool => $value !== null);

        return $this->success($board->for($user, $request->string('month')->toString(), $filters));
    }
}
