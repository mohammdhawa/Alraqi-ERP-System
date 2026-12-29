<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Requests\ReportRequest;
use App\Modules\Performance\Services\Reports\PerformanceReports;
use App\Modules\Performance\Services\Reports\ReportChoices;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** The evaluation's reports (evaluation design §13). `ReportReach` says whose results each caller reads. */
class ReportController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly PerformanceReports $reports) {}

    /** What the reports may be narrowed to: the quarters, units and people this caller reaches. */
    public function filters(Request $request, ReportChoices $choices): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->success($choices->reports($user));
    }

    public function show(ReportRequest $request, string $report): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->success($this->reports->run($report, $user, $request->validated()));
    }
}
