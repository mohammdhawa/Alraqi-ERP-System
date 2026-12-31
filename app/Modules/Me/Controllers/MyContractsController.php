<?php

declare(strict_types=1);

namespace App\Modules\Me\Controllers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Resources\ContractResource;
use App\Modules\HR\Support\ContractHistory;
use App\Modules\Me\Services\SelfEmployee;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * GET /api/me/contracts — the caller's own contracts, «العقد» (contracts
 * design §10.3), newest first. Never HR's note, nor their manager's opinion or
 * that it was asked for. The signed copy is read at /api/me/papers/{id}/file.
 */
class MyContractsController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly SelfEmployee $self,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $employee = $this->self->of($request->user());
        $today = $this->calendar->today();
        $history = ContractHistory::of($employee, $employee->contracts()->with('copy')->get());
        $current = $history->inForceOn($today);

        return $this->success(data: [
            'state'     => $history->stateOn($today, $employee->employment_type)?->toArray(),
            'contracts' => array_map(static fn (EmployeeContract $contract): array => [
                ...ContractResource::dates($contract, $history),
                'standing' => match (true) {
                    $contract === $current                          => 'current',
                    $contract->starts_on->toDateString() > $today   => 'upcoming',
                    default                                         => 'past',
                },
                'copy'     => ContractResource::copy($contract->copy),
            ], array_reverse($history->all())),
        ], message: 'تم جلب عقودك.');
    }
}
