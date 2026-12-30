<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\EmployeeContract;
use Illuminate\Support\Carbon;

/**
 * One person's contracts, in the order they start (contracts design §4.1, §5).
 *
 * Two are never in force on one day: a contract ends on its signed last day or
 * the day before the next one starts, whichever comes first. That, and the
 * state it gives, is worked out here and stored nowhere, so removing a renewal
 * gives the one before it its last day back. It asks the database nothing.
 */
final class ContractHistory
{
    /** «ينتهي قريباً», and HR's first reminder. */
    public const ENDING_DAYS = 60;

    /** From when the manager's opinion is wanted, and the employee told. */
    public const OPINION_DAYS = 30;

    /** @var list<EmployeeContract> */
    private readonly array $contracts;

    /** @param  iterable<EmployeeContract>  $contracts  one person's, in any order */
    public function __construct(iterable $contracts)
    {
        $all = [...$contracts];
        usort($all, static fn (EmployeeContract $a, EmployeeContract $b): int => $a->starts_on <=> $b->starts_on);

        $this->contracts = $all;
    }

    /** @return list<EmployeeContract> the oldest first */
    public function all(): array
    {
        return $this->contracts;
    }

    public function last(): ?EmployeeContract
    {
        return $this->contracts[count($this->contracts) - 1] ?? null;
    }

    /** Its real last day; null while it is open. */
    public function endOf(EmployeeContract $contract): ?string
    {
        $signed = $contract->ends_on?->toDateString();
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
            $from = $was !== null && $was->ends_on?->toDateString() === $signed ? $before->endOf($was) : $signed;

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

    private function after(EmployeeContract $contract): ?EmployeeContract
    {
        $at = array_search($contract, $this->contracts, true);

        return $at === false ? null : ($this->contracts[$at + 1] ?? null);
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
