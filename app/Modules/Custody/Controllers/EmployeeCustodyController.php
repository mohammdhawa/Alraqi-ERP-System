<?php

declare(strict_types=1);

namespace App\Modules\Custody\Controllers;

use App\Modules\Custody\Services\CustodyRecords;
use App\Modules\HR\Models\Employee;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * GET /api/hr/employees/{employee}/custody, the section «العهد» on an
 * employee's record: for whoever records or reads theirs, and themself. It is
 * `CustodyRecords`' to check: no permission of HR's opens it.
 */
class EmployeeCustodyController extends Controller
{
    use ApiRespond;

    public function index(Request $request, Employee $employee, CustodyRecords $records): JsonResponse
    {
        return $this->success($records->person($employee, $request->user()), 'تم جلب عهد الموظف.');
    }
}
