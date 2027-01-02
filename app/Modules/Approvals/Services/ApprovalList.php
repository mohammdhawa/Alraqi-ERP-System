<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Services;

use App\Modules\Approvals\Contracts\RestrictsApprovalVisibility;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Support\ApprovalFilters;
use App\Modules\Approvals\Support\WithHrManager;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Every approval a reader's `approvals.view` reaches: the general list's rows,
 * and HR's home counts from it.
 */
class ApprovalList
{
    /**
     * @param  array<string, mixed>  $filters  validated, as ApprovalFilters takes them
     * @param  array<int, int>  $statuses  none for every status
     * @return Builder<Approval>
     */
    public function query(User $user, array $filters = [], array $statuses = [], bool $withHr = false): Builder
    {
        $scope = RequestRowScopes::forUser($user, 'approvals.view');
        $approvals = Approval::query();

        if (! $scope->isUnrestricted()) {
            $approvals->whereIn('requested_by', $scope->applyTo(Employee::withTrashed()->select('id')));
        }

        $hidden = $this->hiddenSubjectTypes($user);
        if ($hidden !== []) {
            $approvals->whereNotIn('approvable_type', $hidden);
        }

        if ($statuses !== []) {
            $approvals->whereIn('status', $statuses);
        }

        if ($withHr) {
            WithHrManager::apply($approvals);
        }

        return ApprovalFilters::apply($approvals, $filters);
    }

    /**
     * The morph aliases whose chains this user may not read from HR's list
     * (RestrictsApprovalVisibility). A party reads their own on the subject's
     * screens, not here.
     *
     * @return array<int, string>
     */
    private function hiddenSubjectTypes(User $user): array
    {
        return collect(Relation::morphMap())
            ->filter(static fn (string $class): bool => is_a($class, RestrictsApprovalVisibility::class, true)
                && ! $class::mayReadApprovalsWithoutBeingParty($user))
            ->keys()
            ->map(static fn (int|string $alias): string => (string) $alias)
            ->values()
            ->all();
    }
}
