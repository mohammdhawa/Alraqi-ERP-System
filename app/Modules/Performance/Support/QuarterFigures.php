<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/**
 * One person's days in a quarter (evaluation design §7.2): of their own
 * scheduled days, how many leave and excuses took, and how much of the
 * quarter they were employed. Unexcused absence takes nothing: it is scored,
 * not waived.
 */
final readonly class QuarterFigures
{
    /**
     * @param  int  $scheduled  days with a shift, while employed
     * @param  int  $leave  of them, on leave or excused
     * @param  int  $employedDays  calendar days employed in the quarter
     * @param  int  $quarterDays  calendar days in the quarter
     * @param  int  $missingCheckouts  duties with no check-out yet, each once
     */
    public function __construct(
        public int $scheduled,
        public int $leave,
        public int $employedDays,
        public int $quarterDays,
        public int $missingCheckouts,
    ) {}

    /** Percent, to two decimals, for display; `meets()` decides. */
    public function share(): float
    {
        return $this->scheduled === 0 ? 0.0
            : round(($this->scheduled - $this->leave) * $this->employedDays * 100 / ($this->scheduled * $this->quarterDays), 2);
    }

    /** In whole numbers, so exactly the minimum is enough (plan F8). */
    public function meets(int $minimum): bool
    {
        return $this->scheduled > 0
            && ($this->scheduled - $this->leave) * $this->employedDays * 100 >= $minimum * $this->scheduled * $this->quarterDays;
    }
}
