<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Requests\ContractsIndexRequest;
use App\Modules\HR\Resources\ContractResource;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\HR\Services\ContractStatusList;
use App\Modules\HR\Support\ContractHistory;
use App\Shared\Services\ManagementChain;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;

/**
 * Everyone's contracts (contracts design §10.1).
 *
 * ENDPOINT: GET /api/hr/contracts — hr.contracts.manage, filtered to its scope.
 * `counts` obeys every filter but `state`, for the tabs above the list.
 */
class ContractController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly ContractStatusList $list,
        private readonly ManagementChain $chain,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public function index(ContractsIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $today = $this->calendar->today();
        $all = $this->list->rows($request->user(), $today, $filters);
        $state = isset($filters['state']) ? ContractState::from($filters['state']) : null;
        $rows = $state === null ? $all : array_values(array_filter($all, static fn (array $row): bool => $row['state'] === $state));

        $perPage = $this->perPage($request);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $shown = array_slice($rows, ($page - 1) * $perPage, $perPage);
        $this->chain->attachTo((new Employee)->newCollection(array_column($shown, 'employee')));

        return $this->paginated(
            data: JsonResource::collection(new LengthAwarePaginator(
                array_map(fn (array $row): array => $this->row($row['employee'], $row['history'], $row['state'], $request->user(), $today), $shown),
                count($rows),
                $perPage,
                $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath()],
            )),
            message: 'تم جلب العقود.',
            extra: ['counts' => $this->list->counts($all), 'kinds' => ContractKind::describeAll()],
        );
    }

    /** @return array<string, mixed> */
    private function row(Employee $employee, ContractHistory $history, ContractState $state, User $reader, string $today): array
    {
        $last = $history->last();
        $type = $employee->employment_type;

        return [
            'employee'  => [
                ...EmployeeStub::from($employee),
                'department'      => $employee->department?->only(['id', 'name']),
                'job_title'       => $employee->jobTitle?->only(['id', 'name']),
                'employment_type' => $type === null ? null : ['value' => $type->value, 'label' => $type->label()],
            ],
            'state'     => $state->toArray(),
            'lacks_end' => $history->lacksEndFor($type),
            'contract'  => $last === null ? null : ContractResource::for($last, $history, $employee, $reader),
            'days_left' => $last === null ? null : ContractHistory::daysLeft($last, $today),
            'manager'   => EmployeeStub::from($employee->resolvedManager()),
        ];
    }
}
