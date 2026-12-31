<?php

declare(strict_types=1);

namespace App\Modules\Requests\Policies;

use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\User;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Support\RequestReach;
use App\Shared\Support\OutOfScope;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Auth\Access\Response;

/**
 * Who reads one request and its files (administrative requests design §9):
 * whoever sent it, whoever holds a step on it, decided or not, and
 * `hr.requests.view` over the unit they are in today.
 */
class AdministrativeRequestPolicy
{
    public function view(User $user, AdministrativeRequest $request): Response
    {
        if ($user->employee_id !== null && $this->isParty((int) $user->employee_id, $request)) {
            return Response::allow();
        }

        $unit = $request->employee?->department_id;

        if (RequestRowScopes::forUser($user, RequestReach::VIEW)->covers($unit === null ? null : (int) $unit)) {
            return Response::allow();
        }

        return $user->hasPermission(RequestReach::VIEW) ? OutOfScope::deny('هذا الطلب لموظف خارج نطاق صلاحياتك.') : Response::deny();
    }

    private function isParty(int $employeeId, AdministrativeRequest $request): bool
    {
        return $employeeId === (int) $request->employee_id
            || ApprovalStep::query()->whereIn('approval_id', $request->approval()->select('id'))->where('approver_id', $employeeId)->exists();
    }
}
