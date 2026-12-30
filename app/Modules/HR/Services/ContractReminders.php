<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Support\ContractHistory;
use App\Modules\HR\Support\PermissionHolders;
use App\Shared\Services\ManagementChain;

/**
 * The contracts' morning (contracts design §6), over the last contract of each
 * current employee: HR told when one comes to 60 days, to 30, and when it has
 * ended; its employee and their direct manager once at 30. Whatever a missed
 * morning should have sent, the next one does. One entered after it ended is
 * told to HR alone.
 */
class ContractReminders
{
    public function __construct(
        private readonly ContractStatusList $status,
        private readonly ContractNotifier $notifier,
        private readonly ManagementChain $chain,
    ) {}

    /** @return array{employees: int, managers: int, hr: int} how many were told */
    public function run(string $today): array
    {
        $contracts = EmployeeContract::query()->endingWithin(ContractHistory::ENDING_DAYS, $today)->with('employee')->get();
        $ended = static fn (EmployeeContract $contract): bool => $contract->ends_on->toDateString() < $today;
        $daysLeft = static fn (EmployeeContract $contract): int => ContractHistory::daysLeft($contract, $today);

        $near = $contracts->filter(static fn (EmployeeContract $one): bool => ! $ended($one) && $one->hr_60_notified_at === null);
        $soon = $contracts->filter(static fn (EmployeeContract $one): bool => ! $ended($one) && $one->notified_30_at === null
            && $daysLeft($one) <= ContractHistory::OPINION_DAYS);
        $over = $contracts->filter(static fn (EmployeeContract $one): bool => $ended($one) && $one->ended_notified_at === null);

        $managers = $this->chain->attachTo((new Employee)->newCollection($soon->pluck('employee')->all()));

        // Each just before it is sent: a failure never repeats a reminder every
        // morning, and loses that one alone.
        foreach ($soon as $contract) {
            $this->mark([$contract->getKey()], 'notified_30_at');
            rescue(fn () => $this->notifier->expiring($contract));
            $manager = $managers[$contract->employee_id] ?? null;

            if ($manager !== null) {
                rescue(fn () => $this->notifier->opinionWanted($manager, $contract));
            }
        }

        $this->mark($near->modelKeys(), 'hr_60_notified_at');
        $this->mark($over->modelKeys(), 'ended_notified_at');

        return [
            'employees' => $soon->count(),
            'managers'  => count(array_filter($managers)),
            'hr'        => $this->tellHr($today, [...$near->modelKeys(), ...$soon->modelKeys(), ...$over->modelKeys()]),
        ];
    }

    /**
     * Whoever has something new in their scope is told what their page counts.
     *
     * @param  list<int>  $new
     */
    private function tellHr(string $today, array $new): int
    {
        $told = 0;

        foreach ($new === [] ? [] : PermissionHolders::of(EmployeeContracts::PERMISSION) as $holder) {
            $rows = $this->status->rows($holder, $today);
            $theirs = array_filter($rows, static fn (array $row): bool => in_array($row['history']->last()?->getKey(), $new, true));

            if ($theirs !== []) {
                $counts = $this->status->counts($rows);
                rescue(fn () => $this->notifier->hr($holder, $counts['ending'], $counts['ended']));
                $told++;
            }
        }

        return $told;
    }

    /**
     * Bookkeeping, so past the audit trail.
     *
     * @param  list<int>  $contracts
     */
    private function mark(array $contracts, string $column): void
    {
        EmployeeContract::query()->whereKey($contracts)->toBase()->update([$column => now()]);
    }
}
