<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Requests\ContractCopyRequest;
use App\Modules\HR\Requests\PaperReasonRequest;
use App\Modules\HR\Requests\StoreContractRequest;
use App\Modules\HR\Requests\UpdateContractRequest;
use App\Modules\HR\Resources\ContractResource;
use App\Modules\HR\Services\EmployeeContracts;
use App\Modules\HR\Support\ContractHistory;
use App\Modules\HR\Support\PaperReach;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * One employee's contracts (contracts design §4).
 *
 * ENDPOINTS (module prefix /api/hr/employees/{employee}/contracts):
 *   GET    /                   hr.employees.view, over the employee
 *   POST   /                   hr.contracts.manage, over the employee, as the rest
 *   PATCH  /{contract}
 *   DELETE /{contract}
 *   POST   /{contract}/copy    multipart, or a paper on the record
 *
 * `EmployeeContracts` holds the rules, `ContractResource` what a reader sees.
 * The signed copy is read through the filed documents' own file endpoint.
 */
class EmployeeContractController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly EmployeeContracts $contracts,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** All of them, newest first, with what a form needs. */
    public function index(Request $request, Employee $employee): JsonResponse
    {
        $user = $request->user();
        $history = ContractHistory::of($employee, $employee->contracts()->with(ContractResource::LOADS)->get());
        $manages = EmployeeContracts::manages($user, $employee);

        $data = [
            'contracts'  => array_map(
                static fn (EmployeeContract $contract): array => ContractResource::for($contract, $history, $employee, $user),
                array_reverse($history->all()),
            ),
            'state'      => $employee->status->isEmployed()
                ? $history->stateOn($this->calendar->today(), $employee->employment_type)?->toArray()
                : null,
            'lacks_end'  => $history->lacksEndFor($employee->employment_type),
            'manageable' => $manages,
            'kinds'      => ContractKind::describeAll(),
            'hire_date'  => $employee->hire_date?->toDateString(),
        ];

        if ($manages && PaperReach::mayRead($user, EmployeeDocumentType::Contract, $employee)) {
            $data['copies'] = $this->contracts->linkable($employee)->get()->map(static fn (EmployeeDocument $paper): array => [
                'id'            => $paper->id,
                'title'         => $paper->title,
                'issued_at'     => $paper->issued_at?->toDateString(),
                'original_name' => $paper->original_name,
            ])->all();
        }

        return $this->success(data: $data, message: 'تم جلب عقود الموظف.');
    }

    public function store(StoreContractRequest $request, Employee $employee): JsonResponse
    {
        $contract = $this->contracts->record(
            $employee,
            $request->details(),
            $request->user(),
            $request->file('file'),
            $request->paperId(),
            $request->boolean('confirm_shortening'),
        );

        return $this->created(data: $this->one($request, $employee, $contract), message: 'تم تسجيل العقد.');
    }

    public function update(UpdateContractRequest $request, Employee $employee, EmployeeContract $contract): JsonResponse
    {
        $this->contracts->correct($contract, $request->details(), $request->user(), $request->boolean('confirm_shortening'));

        return $this->success(data: $this->one($request, $employee, $contract), message: 'تم حفظ التعديل.');
    }

    public function destroy(PaperReasonRequest $request, Employee $employee, EmployeeContract $contract): JsonResponse
    {
        $this->contracts->remove($contract, $request->validated('reason'), $request->user());

        return $this->success(message: 'أُزيل العقد.');
    }

    public function copy(ContractCopyRequest $request, Employee $employee, EmployeeContract $contract): JsonResponse
    {
        $this->contracts->attach($contract, $request->user(), $request->file('file'), $request->paperId());

        return $this->success(data: $this->one($request, $employee, $contract), message: 'أُرفقت نسخة العقد.');
    }

    /** @return array<string, mixed> among the others, which say when it really ends */
    private function one(Request $request, Employee $employee, EmployeeContract $contract): array
    {
        $all = $employee->contracts()->with(ContractResource::LOADS)->get();

        return ContractResource::for($all->find($contract->getKey()), ContractHistory::of($employee, $all), $employee, $request->user());
    }
}
