<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\HR\Models\Employee;
use App\Modules\HR\Requests\ReturnToWorkRequest;
use App\Modules\HR\Resources\PeriodResource;
use App\Modules\HR\Services\EmployeeReturns;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * One employee's periods of work (end-of-service design §10, §12).
 *
 * ENDPOINTS (module prefix /api/hr/employees/{employee}):
 *   GET  /periods   hr.employees.view; the reasons with hr.separations.manage
 *   POST /return    back at work: hr.separations.manage over the employee
 */
class EmployeePeriodController extends Controller
{
    use ApiRespond;

    public function index(Request $request, Employee $employee): JsonResponse
    {
        return $this->success(PeriodResource::for($employee, $request->user()));
    }

    public function store(ReturnToWorkRequest $request, Employee $employee, EmployeeReturns $returns): JsonResponse
    {
        $employee = $returns->return($employee, $request->validated('returns_on'), $request->place(), $request->user());

        return $this->success([
            'employee_id' => (int) $employee->getKey(),
            'hire_date'   => $employee->hire_date->toDateString(),
            'account'     => EmployeeReturns::account($employee),
        ], 'أُعيد الموظف إلى العمل.');
    }
}
