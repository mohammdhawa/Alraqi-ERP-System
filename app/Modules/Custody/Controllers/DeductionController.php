<?php

declare(strict_types=1);

namespace App\Modules\Custody\Controllers;

use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Requests\DeductionRequest;
use App\Modules\Custody\Requests\ReasonRequest;
use App\Modules\Custody\Requests\TakenRequest;
use App\Modules\Custody\Resources\DeductionResource;
use App\Modules\Custody\Services\CustodyDeductions;
use App\Modules\Custody\Support\CustodyReach;
use App\Shared\Traits\ApiRespond;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * What is taken for a loss or damage (custody design §7, §13). المدير العام
 * decides, and the proposer withdraws, through the approvals' own endpoints.
 *
 * ENDPOINTS (module prefix /api/custody):
 *   POST /incidents/{incident}/deductions   custody.manage
 *   GET  /deductions/{deduction}            whoever records or reads it, and whoever its step is or was with
 *   POST /deductions/{deduction}/cancel     custody.manage
 *   POST /deductions/{deduction}/taken      custody.manage
 */
class DeductionController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly CustodyDeductions $deductions) {}

    public function store(DeductionRequest $request, CustodyIncident $incident): JsonResponse
    {
        $deduction = $this->deductions->propose($incident, (string) $request->validated('amount'), $request->user());

        return $this->created($this->described($deduction, $request), $deduction->approval === null ? 'اعتُمد الحسم، وأُبلغ الموظف.' : 'أُرسل الاقتراح إلى المدير العام.');
    }

    public function show(Request $request, CustodyDeduction $deduction): JsonResponse
    {
        $reader = $request->user();

        $isParty = $reader->employee_id !== null && $deduction->approval?->steps->contains('approver_id', $reader->employee_id) === true;
        if (! $isParty && ! CustodyReach::readsEmployee($reader, $deduction->incident->handover->employee)) {
            // As one that does not exist: a 403 here would mark out the reader's own, which is a 404.
            throw (new ModelNotFoundException)->setModel(CustodyDeduction::class, [$deduction->getKey()]);
        }

        return $this->success($this->described($deduction, $request), 'تم جلب الحسم.');
    }

    public function cancel(ReasonRequest $request, CustodyDeduction $deduction): JsonResponse
    {
        $this->deductions->cancel($deduction, $request->reason(), $request->user());

        return $this->success($this->described($deduction, $request), 'أُلغي الحسم.');
    }

    public function taken(TakenRequest $request, CustodyDeduction $deduction): JsonResponse
    {
        $this->deductions->take($deduction, $request->validated('taken_on'), $request->user());

        return $this->success($this->described($deduction, $request), 'سُجّل تنفيذ الحسم.');
    }

    /** @return array<string, mixed> */
    private function described(CustodyDeduction $deduction, Request $request): array
    {
        return DeductionResource::record($deduction->refresh()->load(DeductionResource::LOADS), $request->user());
    }
}
