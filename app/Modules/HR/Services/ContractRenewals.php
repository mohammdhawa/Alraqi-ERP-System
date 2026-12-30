<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Exceptions\ContractException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Support\ContractHistory;
use App\Shared\Services\ManagementChain;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The direct manager's opinion on renewing a contract (contracts design §7):
 * from 30 days before it ends until a renewal is recorded or its employee
 * leaves. It is advice; HR decides.
 *
 * Whose contracts a manager sees is asked of `ManagementChain` every time, as
 * the approvals ask it: whoever became the manager since sees them, and the
 * one before no longer does.
 */
class ContractRenewals
{
    public function __construct(
        private readonly ManagementChain $chain,
        private readonly EmployeePapers $papers,
    ) {}

    /** @return Collection<int, EmployeeContract> the soonest to end first, each with its employee */
    public function openFor(Employee $manager, string $today): Collection
    {
        // Nearly everyone manages nobody, and the home screen asks for all of them.
        if (! Department::query()->where('manager_id', $manager->getKey())->exists()) {
            return new Collection;
        }

        $contracts = EmployeeContract::query()->endingWithin(ContractHistory::OPINION_DAYS, $today)
            ->with(['employee.department', 'employee.jobTitle', 'adviser'])->get();
        $managers = $this->chain->attachTo((new Employee)->newCollection($contracts->pluck('employee')->all()));

        return $contracts->filter(static fn (EmployeeContract $contract): bool => $managers[$contract->employee_id]?->is($manager) === true)->values();
    }

    /**
     * Those without this manager's own opinion. One the manager before gave
     * stands until theirs, but nothing else tells them it is now theirs to give.
     */
    public function waitingCount(Employee $manager, string $today): int
    {
        return $this->openFor($manager, $today)
            ->reject(static fn (EmployeeContract $contract): bool => $contract->advice !== null && $contract->adviser?->is($manager) === true)
            ->count();
    }

    /**
     * The last answer stands, with its author.
     *
     * @throws ModelNotFoundException<EmployeeContract> it is not this manager's to answer
     * @throws ContractException it has been renewed
     */
    public function answer(Employee $manager, int $contractId, RenewalAdvice $advice, ?string $note, string $today): EmployeeContract
    {
        return DB::transaction(function () use ($manager, $contractId, $advice, $note, $today): EmployeeContract {
            $employee = EmployeeContract::query()->findOrFail($contractId)->employee;

            if ($employee === null || $this->chain->resolve($employee)?->is($manager) !== true) {
                throw (new ModelNotFoundException)->setModel(EmployeeContract::class, [$contractId]);
            }

            // HR records a renewal under the same lock.
            $this->papers->lock($employee);
            $contract = EmployeeContract::query()->with(['employee.department', 'employee.jobTitle'])->findOrFail($contractId);

            if (! EmployeeContract::query()->unrenewed()->whereKey($contractId)->exists()) {
                throw ContractException::conflict('جُدّد هذا العقد.');
            }

            EmployeeContract::query()->endingWithin(ContractHistory::OPINION_DAYS, $today)->findOrFail($contractId);

            $contract->update([
                'advice'      => $advice,
                'advice_note' => $note,
                'advised_by'  => $manager->getKey(),
                'advised_at'  => now(),
            ]);

            return $contract->load('adviser');
        });
    }
}
