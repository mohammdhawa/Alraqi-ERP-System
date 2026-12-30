<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Models\EmployeeContract;

/** What HR says of a contract (contracts design §4). */
final readonly class ContractDetails
{
    public function __construct(
        public ContractKind $kind,
        public string $startsOn,
        public ?string $endsOn,
        public ?string $note,
    ) {}

    /** @param  array<string, mixed>  $data  validated by `ContractRules::details()` */
    public static function from(array $data): self
    {
        return new self(
            ContractKind::from((int) $data['kind']),
            $data['starts_on'],
            $data['ends_on'] ?? null,
            $data['note'] ?? null,
        );
    }

    /**
     * What a request that changes some of a contract asks for in full: what it
     * does not send is as the contract has it, but for a last day its new kind
     * does not take.
     *
     * @param  array<string, mixed>  $sent
     * @return array<string, mixed> not validated yet
     */
    public static function completed(array $sent, EmployeeContract $contract): array
    {
        $input = [
            'kind'      => $contract->kind->value,
            'starts_on' => $contract->starts_on->toDateString(),
            'ends_on'   => $contract->ends_on?->toDateString(),
            'note'      => $contract->hr_note,
            ...$sent,
        ];
        $kind = is_numeric($input['kind']) ? ContractKind::tryFrom((int) $input['kind']) : null;

        if ($kind?->endsOn() === 'none' && ! array_key_exists('ends_on', $sent)) {
            $input['ends_on'] = null;
        }

        return $input;
    }

    /** @return array<string, mixed> */
    public function columns(): array
    {
        return [
            'kind'      => $this->kind,
            'starts_on' => $this->startsOn,
            'ends_on'   => $this->endsOn,
            'hr_note'   => $this->note,
        ];
    }
}
