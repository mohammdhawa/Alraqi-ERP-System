<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\ContractResource;
use App\Modules\HR\Support\ContractHistory;
use App\Shared\Support\RequestRowScopes;

/**
 * Where everyone stands with their contract (contracts design §5, §10.1): one
 * row a current employee the reader manages contracts for, but those who need
 * none and have none. Worked out whole and then paged, since no state is
 * stored; the queries do not grow with the company.
 *
 * @phpstan-type Row array{employee: Employee, history: ContractHistory, state: ContractState}
 */
class ContractStatusList
{
    /**
     * What needs a decision first, by last day; the rest by name.
     *
     * @param  array{department_id?: ?int, kind?: ?int, without_copy?: ?bool, search?: ?string}  $filters  validated
     * @return list<Row>
     */
    public function rows(User $reader, string $today, array $filters = []): array
    {
        $employees = RequestRowScopes::forUser($reader, EmployeeContracts::PERMISSION)->applyTo(Employee::query()->employed())
            ->matchingPeople(array_intersect_key($filters, ['department_id' => 1, 'search' => 1]))
            ->with(['department', 'jobTitle', 'pastPeriods', 'contracts' => static fn ($contracts) => $contracts->with(ContractResource::LOADS)])
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get();

        $kind = isset($filters['kind']) ? ContractKind::from((int) $filters['kind']) : null;
        $withoutCopy = filter_var($filters['without_copy'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $urgent = [];
        $rest = [];

        foreach ($employees as $employee) {
            $history = ContractHistory::of($employee, $employee->contracts);
            $state = $history->stateOn($today, $employee->employment_type);
            $last = $history->last();

            if ($state === null
                || ($kind !== null && $last?->kind !== $kind)
                || ($withoutCopy && ($last === null || $last->copy !== null))) {
                continue;
            }

            $row = ['employee' => $employee, 'history' => $history, 'state' => $state];

            if (in_array($state, [ContractState::Ending, ContractState::Ended], true)) {
                $urgent[] = $row;
            } else {
                $rest[] = $row;
            }
        }

        usort($urgent, static fn (array $a, array $b): int => $a['history']->last()->ends_on <=> $b['history']->last()->ends_on);

        return [...$urgent, ...$rest];
    }

    /**
     * @param  list<Row>  $rows
     * @param  ?string  $state  a tab; all of them without one
     * @return list<Row>
     */
    public static function inState(array $rows, ?string $state): array
    {
        return $state === null ? $rows : array_values(array_filter($rows, static fn (array $row): bool => $row['state']->value === $state));
    }

    /**
     * @param  list<Row>  $rows
     * @return array{ending: int, ended: int, missing: int, upcoming: int, active: int, all: int}
     */
    public function counts(array $rows): array
    {
        $of = static fn (ContractState $state): int => count(array_filter($rows, static fn (array $row): bool => $row['state'] === $state));

        return [
            'ending'   => $of(ContractState::Ending),
            'ended'    => $of(ContractState::Ended),
            'missing'  => $of(ContractState::Missing),
            'upcoming' => $of(ContractState::Upcoming),
            'active'   => $of(ContractState::Active),
            'all'      => count($rows),
        ];
    }
}
