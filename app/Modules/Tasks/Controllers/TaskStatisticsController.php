<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Controllers;

use App\Modules\Tasks\Requests\TaskStatisticsRequest;
use App\Modules\Tasks\Services\TaskStatistics;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * GET /api/tasks/statistics — `tasks.statistics.view` (tasks design §9.4,
 * T16.3; API doc §22.12): counts and ratios, never what a task says.
 */
class TaskStatisticsController extends Controller
{
    use ApiRespond;

    public function __invoke(TaskStatisticsRequest $request, TaskStatistics $statistics): JsonResponse
    {
        return $this->success($statistics->for(
            $request->user(),
            $request->validated('from'),
            $request->validated('to'),
            $request->validated(),
        ));
    }
}
