<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Requests\SeparationFormRequest;
use App\Modules\HR\Requests\StoreSeparationRequest;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * The end of one employee's service (end-of-service design §4, §12).
 *
 * ENDPOINTS (module prefix /api/hr/employees/{employee}/separations), with
 * hr.separations.manage over the employee:
 *   GET  /   their records, and what the form needs (?last_day= for the handover list)
 *   POST /   records it, or the reason of someone who has already left
 */
class EmployeeSeparationController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly EmployeeSeparations $separations) {}

    public function index(SeparationFormRequest $request, Employee $employee): JsonResponse
    {
        return $this->success($this->separations->form($employee, $request->validated('last_day'), $request->user()));
    }

    public function store(StoreSeparationRequest $request, Employee $employee): JsonResponse
    {
        $hadLeft = $employee->status === EmployeeStatus::Terminated;
        $record = $this->separations->store($employee, $request->details(), $request->user());

        return $this->created(
            data: ['id' => $record->id, 'state' => $record->status->toArray()],
            message: $hadLeft ? 'سُجّل سبب انتهاء الخدمة.' : 'سُجّل إنهاء الخدمة.',
        );
    }
}
