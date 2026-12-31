<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Models\EmployeeSeparation;

/** What HR says of a leaving (end-of-service design §4.1). */
final readonly class SeparationDetails
{
    public function __construct(
        public SeparationReason $reason,
        public string $lastDay,
        public ?string $company = null,
        public ?string $explanation = null,
        public ?string $note = null,
        public ?int $nextManagerId = null,
        public bool $leaveVacant = false,
    ) {}

    /** @param  array<string, mixed>  $data  validated by `SeparationRules::details()` */
    public static function from(array $data): self
    {
        return new self(
            SeparationReason::from((int) $data['reason']),
            $data['last_day'],
            $data['company'] ?? null,
            $data['explanation'] ?? null,
            $data['note'] ?? null,
            isset($data['next_manager_id']) ? (int) $data['next_manager_id'] : null,
            (bool) ($data['leave_vacant'] ?? false),
        );
    }

    /** @return array<string, mixed> what a record says now, as a request would send it */
    public static function stored(EmployeeSeparation $record): array
    {
        return [
            'reason'      => $record->reason->value,
            'company'     => $record->company,
            'explanation' => $record->explanation,
            'last_day'    => $record->last_day->toDateString(),
            'note'        => $record->note,
        ];
    }

    /** @return array<string, mixed> with a company or an explanation only where the reason asks for one */
    public function columns(): array
    {
        return [
            'reason'      => $this->reason,
            'company'     => $this->reason->asks() === 'company' ? $this->company : null,
            'explanation' => $this->reason->asks() === 'explanation' ? $this->explanation : null,
            'last_day'    => $this->lastDay,
            'note'        => $this->note,
        ];
    }
}
