<?php

declare(strict_types=1);

namespace App\Modules\Documents\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Exceptions\NotAUnitManagerException;
use App\Modules\Documents\Requests\ApproversIndexRequest;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\Me\Services\SelfEmployee;
use App\Shared\Traits\ApiRespond;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;

/**
 * GET /api/documents/approvers — whom the caller may name as approvers of a
 * document between managers (documents design §5, §7.1): the people
 * `DocumentCreation::checkApprovers` accepts. Sending checks again; this list
 * only spares the creator a refusal.
 */
class ApproverController extends Controller
{
    use ApiRespond;

    public function index(ApproversIndexRequest $request, SelfEmployee $self, UnitManagers $managers): JsonResponse
    {
        $caller = $self->of($request->user());
        $managers->unitOf($caller) ?? throw new NotAUnitManagerException;

        // The units that have a manager by `UnitManagers::unitOf`'s rule: live,
        // and active unless it is the root. The lowest id wins, as there.
        $units = Department::query()
            ->whereNotNull('manager_id')
            ->where(static fn (Builder $query) => $query
                ->where('is_active', true)
                ->orWhere('level', DepartmentLevel::GeneralAdministration->value))
            ->orderBy('id')
            ->get(['id', 'name', 'manager_id'])
            ->unique('manager_id')
            ->keyBy('manager_id');

        $excluded = array_filter([$caller->id, $managers->generalManager()?->id]);

        $people = Employee::query()
            ->whereIn('id', $units->keys()->all())
            ->whereNotIn('id', $excluded)
            ->where('status', EmployeeStatus::Active->value)
            // The engine refuses an approver who cannot sign in
            // (`ApproverResolver::ensureCanAct`), so neither is listed. A raw
            // subquery skips the model's soft-delete scope: `deleted_at` by hand.
            ->whereExists(static fn ($query) => $query
                ->selectRaw('1')
                ->from((new User)->getTable())
                ->whereColumn('users.employee_id', 'employees.id')
                ->where('users.is_active', true)
                ->whereNull('users.deleted_at'))
            ->matchingPeople(['search' => $request->search()])
            ->orderBy('first_name')
            ->orderBy('id')
            ->paginate($this->perPage($request));

        $people->through(static fn (Employee $employee): array => [
            'id'              => $employee->id,
            'full_name'       => $employee->full_name,
            'employee_number' => $employee->employee_number,
            'unit'            => [
                'id'   => $units[$employee->id]->id,
                'name' => $units[$employee->id]->name,
            ],
        ]);

        return $this->paginated(JsonResource::collection($people));
    }
}
