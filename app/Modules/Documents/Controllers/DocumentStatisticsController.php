<?php

declare(strict_types=1);

namespace App\Modules\Documents\Controllers;

use App\Modules\Documents\Exceptions\ViewAllDocumentsForbiddenException;
use App\Modules\Documents\Resources\DocumentResource;
use App\Modules\Documents\Services\DocumentStatistics;
use App\Shared\Traits\ApiRespond;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * GET /api/documents/statistics — `documents.view`, as the list of every
 * document (API doc §20.18).
 */
class DocumentStatisticsController extends Controller
{
    use ApiRespond;

    public function __invoke(Request $request, DocumentStatistics $statistics): JsonResponse
    {
        $request->user()->hasPermission('documents.view') || throw new ViewAllDocumentsForbiddenException;

        $summary = $statistics->summary(CarbonImmutable::now());

        return $this->success([
            'total'     => $summary['total'],
            'by_status' => $summary['by_status'],
            'by_month'  => $summary['by_month'],
            'latest'    => DocumentResource::collection($summary['latest'])->resolve($request),
        ]);
    }
}
