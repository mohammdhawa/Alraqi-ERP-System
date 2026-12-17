<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\PartCriteria;
use App\Modules\Tasks\Services\TaskCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who hears about entry, and on which day (evaluation design §9.5, §11.8;
 * plan G15). Nothing is stored: a dated message goes on the person's first
 * working day of its window, worked out from the dates, so it goes once.
 * Each division is judged by its own deadline.
 */
class EntryReminders
{
    private const DAYS_BEFORE = 2;

    public function __construct(
        private readonly EntryPeople $people,
        private readonly CycleDeadlines $deadlines,
        private readonly UnitManagers $managers,
        private readonly TaskCalendar $calendar,
        private readonly PerformanceNotifier $notifier,
    ) {}

    /** Once the start is committed: everyone with something to enter. */
    public function started(PerformanceCycle $cycle): void
    {
        foreach ($this->waiting($cycle) as $employeeId => $dues) {
            $this->notifier->entryStarted($employeeId, $cycle, array_sum($dues), min(array_keys($dues)));
        }
    }

    /** @return array{due_soon: int, passed_up: int, hr_late: int} notifications sent */
    public function run(string $today): array
    {
        $counts = ['due_soon' => 0, 'passed_up' => 0, 'hr_late' => 0];

        foreach (PerformanceCycle::query()->where('status', CycleStatus::Entry)->with('extensions')->orderBy('id')->get() as $cycle) {
            $counts['due_soon'] += $this->remindDueSoon($cycle, $today);
            $counts['passed_up'] += $this->passUp($cycle, $today);
            $counts['hr_late'] += $this->tellHrsManager($cycle, $today);
        }

        return $counts;
    }

    private function remindDueSoon(PerformanceCycle $cycle, string $today): int
    {
        $sent = 0;

        foreach ($this->waiting($cycle) as $employeeId => $dues) {
            $soon = array_filter($dues, fn (string $due): bool => $today <= $due
                && $this->firstWorkingDay($employeeId, $this->daysBefore($due, self::DAYS_BEFORE), $today), ARRAY_FILTER_USE_KEY);

            if ($soon !== []) {
                $this->notifier->entryDueSoon($employeeId, $cycle, array_sum($soon), min(array_keys($soon)));
                $sent++;
            }
        }

        return $sent;
    }

    private function passUp(PerformanceCycle $cycle, string $today): int
    {
        $sent = 0;

        foreach ($this->passedUp($cycle, $today) as $managerId => $dues) {
            $new = array_filter($dues, fn (string $due): bool => $this->firstWorkingDay($managerId, $this->daysBefore($due, -1), $today), ARRAY_FILTER_USE_KEY);

            if ($new !== []) {
                $this->notifier->entryPassedUp($managerId, $cycle, array_sum($new));
                $sent++;
            }
        }

        return $sent;
    }

    /** Every day they work, while any is late: it is their own department's. */
    private function tellHrsManager(PerformanceCycle $cycle, string $today): int
    {
        $managerId = $this->people->hrManagerId();
        $late = $this->missing($cycle, EvaluationPart::Hr)->get()
            ->filter(fn (PerformanceEvaluation $evaluation): bool => $this->dueOf($cycle, $evaluation) < $today)->count();

        if ($managerId === null || $late === 0 || ! $this->calendar->workingOn([$managerId], $today)[$managerId]) {
            return 0;
        }
        $this->notifier->hrEntryLate($managerId, $cycle, $late);

        return 1;
    }

    /**
     * What each evaluator and each scorer has still to enter.
     *
     * @return array<int, array<string, int>> employee id → deadline → count
     */
    private function waiting(PerformanceCycle $cycle): array
    {
        $waiting = [];
        $add = function (int $employeeId, PerformanceEvaluation $evaluation) use ($cycle, &$waiting): void {
            $due = $this->dueOf($cycle, $evaluation);
            $waiting[$employeeId][$due] = ($waiting[$employeeId][$due] ?? 0) + 1;
        };

        foreach ($this->missing($cycle, EvaluationPart::Manager)->whereNotNull('evaluator_id')->get() as $evaluation) {
            $add((int) $evaluation->evaluator_id, $evaluation);
        }
        foreach ($this->people->scorers() as $scorer) {
            $theirs = $this->people->enterable($scorer, EvaluationPart::Hr)->where('cycle_id', $cycle->id)->whereNull('hr_submitted_at')->get();
            foreach ($theirs as $evaluation) {
                $add((int) $scorer->employee_id, $evaluation);
            }
        }

        return $waiting;
    }

    /**
     * The next manager up of each late part: of those `EntryPeople` lets enter
     * it, the one whose unit is lowest. Asking it keeps the message and the
     * list the same: an inactive unit, a closed account and whoever entered
     * HR's part are climbed past.
     *
     * @return array<int, array<string, int>> manager's employee id → deadline → count
     */
    private function passedUp(PerformanceCycle $cycle, string $today): array
    {
        $late = $this->missing($cycle, EvaluationPart::Manager)->get()
            ->filter(fn (PerformanceEvaluation $evaluation): bool => $this->dueOf($cycle, $evaluation) < $today)->keyBy('id');
        if ($late->isEmpty()) {
            return [];
        }

        $managers = User::query()->where('is_active', true)
            ->whereIn('employee_id', Department::query()->whereNotNull('manager_id')->select('manager_id'))
            ->with('employee')->orderBy('id')->get()
            ->map(fn (User $user): array => [$user, $user->employee === null ? null : $this->managers->unitOf($user->employee)])
            ->filter(static fn (array $row): bool => $row[1] !== null)
            ->sortByDesc(static fn (array $row): int => $row[1]->level->value);
        $passed = [];

        foreach ($managers as [$user]) {
            $theirs = $this->people->enterable($user, EvaluationPart::Manager)->whereKey($late->modelKeys())
                ->where(static fn (Builder $query) => $query->whereNull('evaluator_id')->orWhere('evaluator_id', '!=', $user->employee_id))->pluck('id');

            foreach ($theirs as $id) {
                $due = $this->dueOf($cycle, $late->pull($id));
                $passed[(int) $user->employee_id][$due] = ($passed[(int) $user->employee_id][$due] ?? 0) + 1;
            }
        }

        return $passed;
    }

    /** @return Builder<PerformanceEvaluation> in entry, asked for this part and without it */
    private function missing(PerformanceCycle $cycle, EvaluationPart $part): Builder
    {
        return PartCriteria::askedOf(PerformanceEvaluation::query(), $part)
            ->where('cycle_id', $cycle->id)->where('status', EvaluationStatus::Entry)->whereNull($part->key().'_submitted_at')->orderBy('id');
    }

    private function dueOf(PerformanceCycle $cycle, PerformanceEvaluation $evaluation): string
    {
        return $this->deadlines->dueOn($cycle, $evaluation->division_id === null ? null : (int) $evaluation->division_id);
    }

    private function daysBefore(string $date, int $days): string
    {
        return CarbonImmutable::parse($date)->subDays($days)->toDateString();
    }

    /** Whether today is their first working day from a date on. */
    private function firstWorkingDay(int $employeeId, string $from, string $today): bool
    {
        return $today >= $from && $this->calendar->nextWorkingDay($employeeId, $this->daysBefore($from, 1)) === $today;
    }
}
