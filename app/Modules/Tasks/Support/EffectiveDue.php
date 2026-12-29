<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Support;

/**
 * A task's effective due date (tasks design §7): the due date, or the first
 * working day after it. `reason` says why the due date itself is not a
 * working day — `holiday` (with its name), `leave` or `day_off` — and is null
 * when it is one, or when nothing within the limit was and the date stands.
 */
final readonly class EffectiveDue
{
    public function __construct(
        public string $date,
        public bool $moved,
        public ?string $reason,
        public ?string $holiday,
    ) {}

    /**
     * @return array{date: string, moved: bool, reason: ?string, holiday: ?string}
     */
    public function toArray(): array
    {
        return ['date' => $this->date, 'moved' => $this->moved, 'reason' => $this->reason, 'holiday' => $this->holiday];
    }
}
