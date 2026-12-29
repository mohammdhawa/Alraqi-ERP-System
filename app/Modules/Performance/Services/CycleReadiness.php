<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Enums\AttendanceRecordStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Documents\Services\HrSenders;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeWarning;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Support\CyclePerson;
use App\Modules\Performance\Support\QuarterFigures;
use Illuminate\Support\Collection;

/** What HR should settle before starting a cycle. It warns; it never blocks (evaluation design §7; plan F10). */
class CycleReadiness
{
    public function __construct(
        private readonly AttendanceCalendar $calendar,
        private readonly CyclePeople $people,
        private readonly QuarterDays $days,
        private readonly UnitManagers $managers,
        private readonly HrSenders $hr,
        private readonly EntryPeople $entry,
    ) {}

    /** @return array<string, mixed> */
    public function for(PerformanceCycle $cycle): array
    {
        $people = $this->people->for($cycle);
        $checkouts = $this->missingCheckouts($cycle, $people);

        return [
            'over'   => $this->calendar->today() > $cycle->ends_on->toDateString(),
            'people' => $people->count(),
            'settle' => [
                'missing_checkouts'     => $this->counted($people, $checkouts),
                'unclassified_warnings' => $this->counted($people, $this->unclassifiedWarnings($cycle)),
                'without_manager'       => $this->stubs($people->filter(static fn (CyclePerson $person): bool => $person->evaluatorId === null)),
                'under_the_board'       => $this->stubs($people->filter(static fn (CyclePerson $person): bool => $person->boardOnly)),
                'without_scorer'        => $this->stubs($this->withoutScorer($people)),
                'undated_departures'    => $this->employees($this->people->undated()),
                'departed_but_active'   => $this->employees($this->people->departedButActive($this->calendar->today())),
            ],
            'vacant' => [
                'general_manager' => $this->managers->generalManager() === null,
                'hr_manager'      => $this->hr->hrUnit()?->manager === null,
            ],
        ];
    }

    /**
     * Only people with a check-in marked so near the quarter have their days
     * read, since reading a quarter costs far more than this query. The days
     * themselves then say which duties are the quarter's: a duty's check-in
     * may come before its first day.
     *
     * @param  Collection<int, CyclePerson>  $people
     * @return array<int, int> employee id → duties with no check-out
     */
    private function missingCheckouts(PerformanceCycle $cycle, Collection $people): array
    {
        $marked = AttendanceRecord::query()->checkIns()->where('status', AttendanceRecordStatus::MissingCheckout)
            ->inDateRange($cycle->starts_on->copy()->subWeek()->toDateString(), $cycle->ends_on->toDateString())
            ->distinct()->pluck('employee_id')->all();

        return array_filter(array_map(
            static fn (QuarterFigures $figures): int => $figures->missingCheckouts,
            $this->days->for($people->only($marked), $cycle->period()),
        ));
    }

    /**
     * Those whose HR part nobody could enter: most often the one scorer, who
     * may not enter their own (plan G13). HR's manager's is not HR's to enter.
     *
     * @param  Collection<int, CyclePerson>  $people
     * @return Collection<int, CyclePerson>
     */
    private function withoutScorer(Collection $people): Collection
    {
        $hrManagerId = $this->entry->hrManagerId();
        $scorers = $this->entry->scorers()->map(fn (User $scorer): array => [$scorer, $this->entry->scopeOf($scorer), $this->entry->managedBy($scorer->employee)]);

        return $people->filter(fn (CyclePerson $person): bool => $person->evaluatorId !== null && $person->employee->id !== $hrManagerId
            && ! $scorers->contains(fn (array $scorer): bool => $this->entry->scores($scorer[0], $scorer[1], $scorer[2], $person->employee->id, $person->departmentId, $person->evaluatorId, $hrManagerId)));
    }

    /** @return array<int, int> employee id → warnings of the quarter with no type */
    private function unclassifiedWarnings(PerformanceCycle $cycle): array
    {
        return EmployeeWarning::query()->whereNull('warning_type_id')
            ->whereDate('issued_on', '>=', $cycle->starts_on->toDateString())
            ->whereDate('issued_on', '<=', $cycle->ends_on->toDateString())
            ->pluck('employee_id')->countBy()->all();
    }

    /**
     * @param  Collection<int, CyclePerson>  $people
     * @param  array<int, int>  $counts  by employee id
     * @return array<int, array{employee: ?array<string, mixed>, count: int}>
     */
    private function counted(Collection $people, array $counts): array
    {
        return $people->filter(static fn (CyclePerson $person): bool => isset($counts[$person->employee->id]))
            ->map(static fn (CyclePerson $person): array => ['employee' => EmployeeStub::from($person->employee), 'count' => $counts[$person->employee->id]])
            ->values()->all();
    }

    /**
     * @param  Collection<int, CyclePerson>  $people
     * @return array<int, ?array<string, mixed>>
     */
    private function stubs(Collection $people): array
    {
        return $people->map(static fn (CyclePerson $person): ?array => EmployeeStub::from($person->employee))->values()->all();
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, ?array<string, mixed>>
     */
    private function employees(Collection $employees): array
    {
        return $employees->map(static fn (Employee $employee): ?array => EmployeeStub::from($employee))->values()->all();
    }
}
