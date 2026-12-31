<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * One person's contracts, in the order they start (contracts design §4.1, §5).
 *
 * Two are never in force on one day: a contract ends on its signed last day or
 * the day before the next one starts, whichever comes first. That, and the
 * state it gives, is worked out here and stored nowhere, so removing a renewal
 * gives the one before it its last day back. It asks the database nothing.
 *
 * A PERIOD OF WORK ENDS ITS CONTRACTS (end-of-service design §10): one begun
 * before someone's last day ends on it at the latest, whatever it was signed
 * for, and says nothing of where they stand once they are back. A renewal
 * recorded before they left, to begin after it, never counted.
 */
final class ContractHistory
{
    /** «ينتهي قريباً», and HR's first reminder. */
    public const ENDING_DAYS = 60;

    /** From when the manager's opinion is wanted, and the employee told. */
    public const OPINION_DAYS = 30;

    /** @var list<EmployeeContract> */
    private readonly array $contracts;

    /**
     * @param  iterable<EmployeeContract>  $contracts  one person's, in any order
     * @param  iterable<EmployeeSeparation>  $past  their periods of work that are over, oldest first
     */
    public function __construct(iterable $contracts, private readonly iterable $past = [])
    {
        $all = [...$contracts];
        usort($all, static fn (EmployeeContract $a, EmployeeContract $b): int => $a->starts_on <=> $b->starts_on);

        $this->contracts = $all;
    }

    /**
     * Reads `pastPeriods`: load it with the employees when there are many.
     *
     * @param  iterable<EmployeeContract>  $contracts
     */
    public static function of(Employee $employee, iterable $contracts): self
    {
        return new self($contracts, $employee->pastPeriods);
    }

    /**
     * The same person's, were these their contracts.
     *
     * @param  iterable<EmployeeContract>  $contracts
     */
    public function with(iterable $contracts): self
    {
        return new self($contracts, $this->past);
    }

    /** @return list<EmployeeContract> the oldest first */
    public function all(): array
    {
        return $this->contracts;
    }

    /** The one that says where they stand; null when they have none since their last period of work ended. */
    public function last(): ?EmployeeContract
    {
        return Arr::last($this->contracts, fn (EmployeeContract $one): bool => $this->periodEndOf($one) === null);
    }

    /** Its real last day; null while it is open. */
    public function endOf(EmployeeContract $contract): ?string
    {
        $signed = $this->ownEndOf($contract);
        $next = $this->after($contract);

        if ($next === null) {
            return $signed;
        }

        $before = $next->starts_on->copy()->subDay()->toDateString();

        return $signed === null ? $before : min($signed, $before);
    }

    public function inForceOn(string $day): ?EmployeeContract
    {
        foreach ($this->contracts as $contract) {
            $end = $this->endOf($contract);

            if ($contract->starts_on->toDateString() <= $day && ($end === null || $day <= $end)) {
                return $contract;
            }
        }

        return null;
    }

    /** Null for whoever needs no contract and has none. */
    public function stateOn(string $today, ?EmploymentType $type): ?ContractState
    {
        $last = $this->last();

        if ($last === null) {
            return self::isNeededBy($type) ? ContractState::Missing : null;
        }

        $end = $last->ends_on?->toDateString();

        return match (true) {
            $this->lacksEndFor($type)                       => ContractState::Missing,
            $last->starts_on->toDateString() > $today       => $this->inForceOn($today) === null ? ContractState::Upcoming : ContractState::Active,
            $end !== null && $end < $today                  => ContractState::Ended,
            $end !== null && $end <= self::endingBy($today) => ContractState::Ending,
            default                                         => ContractState::Active,
        };
    }

    /** «متعاقد» whose last contract has no last day: nothing would ever be reminded. */
    public function lacksEndFor(?EmploymentType $type): bool
    {
        $last = $this->last();

        return $type === EmploymentType::Contracted && $last !== null && $last->ends_on === null;
    }

    /**
     * The contracts the one after them now ends sooner, by more than the one
     * day of an ordinary renewal. A last day corrected on the contract itself
     * is meant, and is not one of them.
     *
     * @return list<array{contract: EmployeeContract, from: ?string, to: string}>
     */
    public function shortenedFrom(self $before): array
    {
        $shortened = [];

        foreach ($this->contracts as $contract) {
            $signed = $contract->ends_on?->toDateString();
            $to = $this->endOf($contract);
            $was = $before->find($contract);
            $from = $was !== null && $was->ends_on?->toDateString() === $signed ? $before->endOf($was) : $this->ownEndOf($contract);

            if ($to !== null && ($from === null || Carbon::parse($to)->addDay()->toDateString() < $from)) {
                $shortened[] = ['contract' => $contract, 'from' => $from, 'to' => $to];
            }
        }

        return $shortened;
    }

    /** Days from today to its signed last day: 0 on that day, less once it has ended, null while it has none. */
    public static function daysLeft(EmployeeContract $contract, string $today): ?int
    {
        return $contract->ends_on === null ? null : (int) Carbon::parse($today)->diffInDays($contract->ends_on->toDateString());
    }

    /** H9: a contracted or tenured employee, and whoever's type nobody has said. */
    private static function isNeededBy(?EmploymentType $type): bool
    {
        return in_array($type, [null, EmploymentType::Contracted, EmploymentType::Tenured], true);
    }

    private static function endingBy(string $today): string
    {
        return Carbon::parse($today)->addDays(self::ENDING_DAYS)->toDateString();
    }

    /** Its last day but for the contracts after it: as signed, or its period's. */
    private function ownEndOf(EmployeeContract $contract): ?string
    {
        $signed = $contract->ends_on?->toDateString();
        $period = $this->periodEndOf($contract);

        return $signed === null || $period === null ? $signed ?? $period : min($signed, $period);
    }

    /** The last day of the period it was of; null when that one goes on. */
    private function periodEndOf(EmployeeContract $contract): ?string
    {
        foreach ($this->past as $period) {
            if ($contract->starts_on->lte($period->last_day) || self::isBefore($contract, $period)) {
                return $period->last_day->toDateString();
            }
        }

        return null;
    }

    /** Recorded while that period went on; `EmployeeContract::scopeOfThisPeriod()` asks the same. */
    private static function isBefore(EmployeeContract $contract, EmployeeSeparation $period): bool
    {
        return $contract->created_at !== null && $period->closed_at !== null && $contract->created_at->lt($period->closed_at);
    }

    /** The next one, but for those that never counted. */
    private function after(EmployeeContract $contract): ?EmployeeContract
    {
        $at = array_search($contract, $this->contracts, true);

        return $at === false ? null : Arr::first(
            array_slice($this->contracts, $at + 1),
            fn (EmployeeContract $next): bool => ($end = $this->periodEndOf($next)) === null || $next->starts_on->toDateString() <= $end,
        );
    }

    private function find(EmployeeContract $contract): ?EmployeeContract
    {
        foreach ($this->contracts as $one) {
            if ($one->getKey() !== null && $one->getKey() === $contract->getKey()) {
                return $one;
            }
        }

        return null;
    }
}
