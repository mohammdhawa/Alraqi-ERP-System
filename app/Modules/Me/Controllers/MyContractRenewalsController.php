<?php

declare(strict_types=1);

namespace App\Modules\Me\Controllers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Requests\RenewalAdviceRequest;
use App\Modules\HR\Resources\ContractResource;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\HR\Services\ContractRenewals;
use App\Modules\HR\Support\ContractHistory;
use App\Modules\Me\Services\SelfEmployee;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * «تجديد العقود», the direct manager's (contracts design §7).
 *
 * ENDPOINTS (module prefix /api/me):
 *   GET /api/me/contract-renewals
 *   PUT /api/me/contract-renewals/{contract}
 *
 * Not the signed copy, not the pay, not HR's note. Another's is a 404.
 */
class MyContractRenewalsController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly SelfEmployee $self,
        private readonly ContractRenewals $renewals,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $contracts = $this->renewals->openFor($this->self->of($request->user()), $this->calendar->today());

        return $this->success(data: $contracts->map($this->row(...))->all(), message: 'تم جلب العقود التي تنتظر رأيك.');
    }

    public function update(RenewalAdviceRequest $request, int $contract): JsonResponse
    {
        $answered = $this->renewals->answer(
            $this->self->of($request->user()),
            $contract,
            $request->advice(),
            $request->validated('note'),
            $this->calendar->today(),
        );

        return $this->success(data: $this->row($answered), message: 'تم حفظ رأيك.');
    }

    /** @return array<string, mixed> */
    private function row(EmployeeContract $contract): array
    {
        $employee = $contract->employee;

        return [
            'id'        => $contract->id,
            'employee'  => [
                ...EmployeeStub::from($employee),
                'department' => $employee->department?->only(['id', 'name']),
                'job_title'  => $employee->jobTitle?->only(['id', 'name']),
            ],
            'kind'      => $contract->kind->toArray(),
            'starts_on' => $contract->starts_on->toDateString(),
            'ends_on'   => $contract->ends_on->toDateString(),
            'days_left' => ContractHistory::daysLeft($contract, $this->calendar->today()),
            'opinion'   => ContractResource::opinion($contract),
        ];
    }
}
