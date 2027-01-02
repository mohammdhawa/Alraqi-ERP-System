<?php

declare(strict_types=1);

namespace App\Modules\Custody\Controllers;

use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Requests\CorrectHandoverRequest;
use App\Modules\Custody\Requests\HandOverRequest;
use App\Modules\Custody\Requests\ReasonRequest;
use App\Modules\Custody\Requests\ReturnRequest;
use App\Modules\Custody\Resources\HandoverResource;
use App\Modules\Custody\Services\CustodyHandovers;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * Handing items over (custody design §5, §13), with custody.manage. One's own
 * is refused.
 *
 * ENDPOINTS (module prefix /api/custody/handovers):
 *   POST  /                     one person, several items
 *   PATCH /{handover}           until it is signed
 *   POST  /{handover}/cancel    until it is signed
 *   POST  /{handover}/return
 *   PATCH /{handover}/return    its condition and note, until the item is someone's again
 */
class HandoverController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly CustodyHandovers $handovers) {}

    public function store(HandOverRequest $request): JsonResponse
    {
        $handovers = $this->handovers->handOver($request->employee(), $request->day(), $request->validated('items'), $request->user());

        return $this->created($handovers->map(HandoverResource::record(...))->all(), 'سُجّل التسليم، وأُرسل إلى الموظف ليوقّع.');
    }

    public function update(CorrectHandoverRequest $request, CustodyHandover $handover): JsonResponse
    {
        $this->handovers->correct($handover, $request->changes(), $request->user());

        return $this->success(HandoverResource::record($handover->refresh()), 'حُفظ التصحيح، وأُرسل إلى الموظف ليوقّع.');
    }

    public function cancel(ReasonRequest $request, CustodyHandover $handover): JsonResponse
    {
        $this->handovers->cancel($handover, $request->reason(), $request->user());

        return $this->success(HandoverResource::record($handover->refresh()), 'أُلغي التسليم.');
    }

    public function takeBack(ReturnRequest $request, CustodyHandover $handover): JsonResponse
    {
        $this->handovers->takeBack($handover, $request->validated(), $request->user());

        return $this->success(HandoverResource::record($handover->refresh()), 'سُجّلت الإعادة.');
    }

    public function correctReturn(ReturnRequest $request, CustodyHandover $handover): JsonResponse
    {
        $this->handovers->correctReturn($handover, $request->validated(), $request->user());

        return $this->success(HandoverResource::record($handover->refresh()), 'حُفظ التصحيح.');
    }
}
