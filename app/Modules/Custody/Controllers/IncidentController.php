<?php

declare(strict_types=1);

namespace App\Modules\Custody\Controllers;

use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Requests\IncidentRequest;
use App\Modules\Custody\Requests\ReasonRequest;
use App\Modules\Custody\Resources\IncidentResource;
use App\Modules\Custody\Services\CustodyIncidents;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * What was lost or damaged (custody design §7, §13), with custody.manage.
 * One's own is refused.
 *
 * ENDPOINTS (module prefix /api/custody):
 *   POST  /handovers/{handover}/incidents
 *   PATCH /incidents/{incident}          until a deduction is waiting or approved
 *   POST  /incidents/{incident}/waive    «بلا حسم»
 */
class IncidentController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly CustodyIncidents $incidents) {}

    public function store(IncidentRequest $request, CustodyHandover $handover): JsonResponse
    {
        $incident = $this->incidents->record($handover, $request->validated(), $request->user());

        return $this->created(IncidentResource::record($incident->refresh(), $request->user()), 'سُجّل ما حدث، وأُبلغ الموظف.');
    }

    public function update(IncidentRequest $request, CustodyIncident $incident): JsonResponse
    {
        $this->incidents->correct($incident, $request->validated(), $request->user());

        return $this->success(IncidentResource::record($incident->refresh(), $request->user()), 'حُفظ التصحيح.');
    }

    public function waive(ReasonRequest $request, CustodyIncident $incident): JsonResponse
    {
        $this->incidents->waive($incident, $request->reason(), $request->user());

        return $this->success(IncidentResource::record($incident->refresh(), $request->user()), 'سُجّل بلا حسم، وأُبلغ المدير العام.');
    }
}
