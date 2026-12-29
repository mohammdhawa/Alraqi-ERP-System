<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/**
 * One person's attendance in a quarter, as criterion 01 counts it (evaluation
 * design §8.1): what the proposed score is read from, and the days it names.
 */
final readonly class AttendanceFigures
{
    /**
     * @param  int  $absences  unexcused days; a guard's missed duty is three
     * @param  int  $late  arrivals past the grace
     * @param  int  $early  departures past the grace
     * @param  int  $missingCheckouts  uncorrected, once a duty; each counts as one early departure
     * @param  bool  $canRecord  an active account now, or a check-in in the period (plan G4)
     * @param  list<array{date: string, kind: 'absent'|'late'|'early'|'missing_checkout', minutes: ?int}>  $days
     */
    public function __construct(
        public int $absences,
        public int $late,
        public int $early,
        public int $missingCheckouts,
        public bool $canRecord,
        public array $days = [],
    ) {}

    public function lateOrEarly(): int
    {
        return $this->late + $this->early + $this->missingCheckouts;
    }

    /** @return array{absences: int, late: int, early: int, missing_checkouts: int, can_record: bool, days: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'absences'          => $this->absences,
            'late'              => $this->late,
            'early'             => $this->early,
            'missing_checkouts' => $this->missingCheckouts,
            'can_record'        => $this->canRecord,
            'days'              => $this->days,
        ];
    }
}
