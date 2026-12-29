<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

/**
 * One version of the company's rules (evaluation design §6.2): the thresholds
 * the proposed scores are read from, and the minimums and deadlines. Each
 * threshold is keyed by score, 5 down to 2; what meets none of them scores 1.
 */
final readonly class PerformanceRules
{
    /**
     * @param  array<int, int>  $absences  score → the most unexcused absences it allows
     * @param  array<int, int>  $lateness  score → the most late and early days it allows
     * @param  array<int, int>  $tasks  score → the least percent of tasks on time it needs
     * @param  int  $minDayShare  percent of the employee's own scheduled days (D1)
     * @param  int  $minWeightShare  percent of the weights that must be scored
     */
    public function __construct(
        public array $absences,
        public array $lateness,
        public array $tasks,
        public int $minDayShare,
        public int $minWeightShare,
        public int $entryDays,
        public int $reviewDays,
        public int $reviewRequestDays,
    ) {}

    public static function defaults(): self
    {
        return new self(
            absences: [5 => 0, 4 => 1, 3 => 2, 2 => 4],
            lateness: [5 => 2, 4 => 5, 3 => 9, 2 => 15],
            tasks: [5 => 95, 4 => 85, 3 => 70, 2 => 50],
            minDayShare: 60,
            minWeightShare: 60,
            entryDays: 10,
            reviewDays: 5,
            reviewRequestDays: 7,
        );
    }

    /** @param  array<string, mixed>  $rules  as stored, and as the form sends them */
    public static function fromArray(array $rules): self
    {
        return new self(
            absences: self::byScore($rules['absences']),
            lateness: self::byScore($rules['lateness']),
            tasks: self::byScore($rules['tasks']),
            minDayShare: (int) $rules['min_day_share'],
            minWeightShare: (int) $rules['min_weight_share'],
            entryDays: (int) $rules['entry_days'],
            reviewDays: (int) $rules['review_days'],
            reviewRequestDays: (int) $rules['review_request_days'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'absences'            => $this->absences,
            'lateness'            => $this->lateness,
            'tasks'               => $this->tasks,
            'min_day_share'       => $this->minDayShare,
            'min_weight_share'    => $this->minWeightShare,
            'entry_days'          => $this->entryDays,
            'review_days'         => $this->reviewDays,
            'review_request_days' => $this->reviewRequestDays,
        ];
    }

    /**
     * Best score first, whatever order they come in: MySQL sorts a JSON
     * object's keys.
     *
     * @param  array<int|string, mixed>  $thresholds
     * @return array<int, int>
     */
    private static function byScore(array $thresholds): array
    {
        krsort($thresholds);

        return array_map(intval(...), $thresholds);
    }
}
