<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\HR\Exceptions\SeparationException;
use App\Modules\HR\Exports\EmployeesExport;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Policies\EmployeePolicy;
use App\Modules\HR\Requests\EmployeeIndexRequest;
use App\Modules\HR\Requests\EmployeeRequest;
use App\Modules\HR\Resources\EmployeeResource;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Services\EmployeeService;
use App\Shared\Export\ExportDownload;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * EmployeeController
 *
 * Thin REST controller for the Employees resource: validated request in, one
 * service call, one Resource, one envelope. No queries, transactions or
 * business branching live here (C2, C3).
 *
 * Every action that renders EmployeeResource first warms its field scopes
 * (`RequestRowScopes::warm`) — since GAP-3 the pay and identity gates are per
 * row, and warming resolves them here so the Resource only reads a memo. It is
 * the same debt as eager-loading: whoever picks the Resource owes it.
 *
 * ⚠️ WARM `request()`, NOT THE FORMREQUEST. A FormRequest is a COPY of the
 * base request with its own attribute bag, and a Resource is rendered against
 * the base one — warming the FormRequest leaves the memo where the Resource
 * never looks, and every row's gate resolves the scope again.
 * `EmployeeScopedFieldsTest` counts the walks and fails if that happens.
 *
 * ENDPOINTS (module prefix /api/hr):
 *   GET    /api/hr/employees            index
 *   POST   /api/hr/employees            store
 *   GET    /api/hr/employees/{employee} show
 *   PUT    /api/hr/employees/{employee} update
 *   DELETE /api/hr/employees/{employee} destroy
 */
class EmployeeController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly EmployeeService $employeeService,
        private readonly EmployeePolicy $policy,
    ) {}

    /**
     * The controller is the only layer that knows a query string exists (C1):
     * it resolves and clamps `per_page` and hands the service an int plus a
     * validated filter array. The service stays callable from a console command
     * with no HTTP present.
     *
     * ROW SCOPE (GAP-3): a list is FILTERED, not refused — a division head
     * sees their subtree, and `meta.total` counts only that. The decision is
     * the policy's; this action only carries the answer to the service, which
     * takes it as a required argument so no caller can forget it.
     */
    public function index(EmployeeIndexRequest $request): JsonResponse
    {
        RequestRowScopes::warm(request(), EmployeeResource::FIELD_PERMISSIONS);

        $employees = $this->employeeService->paginate(
            scope: $this->policy->listScope(
                $request->user(),
                $request->validated(),
                $request->validated('sort'),
            ),
            perPage: $this->perPage($request),
            filters: $request->validated(),
            sort: $request->validated('sort'),
        );

        return $this->paginated(
            data: EmployeeResource::collection($employees),
            message: 'تم جلب الموظفين.',
        );
    }

    /** The list as it stands, all pages of it, in Excel. */
    public function export(EmployeeIndexRequest $request, EmployeesExport $export, ExportDownload $download): Response
    {
        $reader = $request->user();

        return $download->send(
            $export->file($reader, $request->validated(), $request->validated('sort')),
            $request,
            salary: $reader->hasPermission(EmployeeResource::VIEW_SALARY),
            identity: $reader->hasPermission(EmployeeResource::VIEW_IDENTITY),
        );
    }

    public function store(EmployeeRequest $request): JsonResponse
    {
        $made = $this->employeeService->create($request->validated());
        $employee = $made['employee'];

        RequestRowScopes::warm(request(), EmployeeResource::FIELD_PERMISSIONS);

        // The account beside the employee, and its temporary password — the
        // only time it is ever shown (EMPLOYEE_ACCOUNT_ON_CREATE_DESIGN.md §2).
        return $this->created(
            data: new EmployeeResource($this->employeeService->prepareForResource($employee)),
            message: 'تم إنشاء الموظف وحساب دخوله.',
            extra: ['account' => [
                'user_id'            => $made['user']->getKey(),
                'login'              => $employee->employee_number,
                'temporary_password' => $made['temporary_password'],
            ]],
        );
    }

    /**
     * Eager-loading a model the controller already holds is permitted and is
     * required here: EmployeeResource renders the department, title and direct
     * manager objects, and a Resource that dereferences an unloaded relation
     * breaks its own contract. Whoever picks the Resource owes it the relations
     * it reads.
     */
    public function show(Employee $employee): JsonResponse
    {
        RequestRowScopes::warm(request(), EmployeeResource::FIELD_PERMISSIONS);

        return $this->success(
            data: new EmployeeResource($this->employeeService->prepareForResource($employee)),
            message: 'تم جلب بيانات الموظف.',
        );
    }

    /**
     * The service reloads the relations and re-resolves the manager, because an
     * update may have moved the employee to another unit — and the manager is
     * read from the unit, so a stale relation would name the manager of the
     * department they just left. See EmployeeService::prepareForResource().
     */
    public function update(EmployeeRequest $request, Employee $employee): JsonResponse
    {
        $employee = $this->employeeService->update($employee, $request->validated());

        RequestRowScopes::warm(request(), EmployeeResource::FIELD_PERMISSIONS);

        return $this->success(
            data: new EmployeeResource($this->employeeService->prepareForResource($employee)),
            message: 'تم تحديث بيانات الموظف.',
        );
    }

    /** One's own is refused, a leaving on record or not: the other refusal would tell them (end-of-service design §9). */
    public function destroy(Request $request, Employee $employee): JsonResponse
    {
        if (EmployeeSeparations::isOwn($request->user(), (int) $employee->getKey())) {
            throw SeparationException::forbidden('لا يمكنك حذف سجلك.');
        }
        $this->employeeService->delete($employee);

        // 200 with a message, never 204 — Symfony strips a 204 body and the
        // Arabic message would never reach the client (C19).
        return $this->success(message: 'تم حذف الموظف.');
    }
}
