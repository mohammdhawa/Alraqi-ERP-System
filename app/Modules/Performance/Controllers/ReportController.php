<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Requests\ReportRequest;
use App\Modules\Performance\Services\Reports\PerformanceReports;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/** The evaluation's reports (evaluation design §13). `ReportReach` says whose results each caller reads. */
class ReportController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly PerformanceReports $reports) {}

    public function show(ReportRequest $request, string $report): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->success($this->reports->run($report, $user, $request->validated()));
    }
}
