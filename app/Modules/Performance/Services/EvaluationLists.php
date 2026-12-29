<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceEvaluationVersion;
use App\Modules\Performance\Requests\EvaluationsIndexRequest;
use App\Modules\Performance\Support\Proposal;
use App\Shared\Support\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/** What each party has to enter, and what they submitted (evaluation design §14). `EntryPeople` says whose. */
class EvaluationLists
{
    public function __construct(
        private readonly EntryPeople $people,
        private readonly PartPresenter $presenter,
        private readonly ProposedScores $proposals,
        private readonly EvaluationSteps $steps,
        private readonly EvaluationReaders $readers,
    ) {}

    /**
     * The manager's parts: still to enter, those passed up included; or those
     * this user submitted.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function toEnter(User $user, bool $submitted, array $filters, int $perPage): LengthAwarePaginator
    {
        $page = $this->page($this->reach($user, EvaluationsIndexRequest::TO_ENTER, $submitted), EvaluationPart::Manager, $filters, $perPage);
        $submitters = $this->submitters($page, EvaluationPart::Manager);

        return $page->through(fn (PerformanceEvaluation $evaluation): array => $this->row($evaluation, EvaluationPart::Manager, $submitters) + [
            'passed_up' => (int) $evaluation->evaluator_id !== (int) $user->employee?->id,
        ]);
    }

    /**
     * HR's grid: each row with its three criteria, attendance proposed for
     * the page's own people only.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function hrEntry(User $user, bool $submitted, array $filters, int $perPage): LengthAwarePaginator
    {
        $page = $this->page($this->reach($user, EvaluationsIndexRequest::HR_ENTRY, $submitted), EvaluationPart::Hr, $filters, $perPage);
        $attendance = $submitted ? [] : $this->proposals->attendance($page->getCollection());
        $submitters = $this->submitters($page, EvaluationPart::Hr);

        return $page->through(fn (PerformanceEvaluation $evaluation): array => $this->row($evaluation, EvaluationPart::Hr, $submitters) + [
            'scores' => $this->scores($evaluation, $attendance[$evaluation->id] ?? null),
        ]);
    }

    /**
     * A list's filters: the cycles in which this user has something in that
     * list (an entry list's both halves), newest first, and those cycles' إدارات — of
     * `$cycleId` when given. Never a cycle or unit they have nothing in.
     *
     * @return array{cycles: list<array<string, mixed>>, divisions: list<array{id: int, name: string}>}
     */
    public function filters(User $user, string $view, ?int $cycleId): array
    {
        $lists = match ($view) {
            EvaluationsIndexRequest::AWAITING_ME => [$this->waitingOn($this->steps->awaiting($user))],
            EvaluationsIndexRequest::UNIT        => [$this->readers->openable($user)],
            default                              => [$this->reach($user, $view, submitted: false), $this->reach($user, $view, submitted: true)],
        };
        $pairs = collect($lists)
            ->flatMap(static fn (Builder $list) => $list->toBase()->distinct()->get(['cycle_id', 'division_id']))
            ->map(static fn (object $pair): array => ['cycle' => (int) $pair->cycle_id, 'division' => $pair->division_id === null ? null : (int) $pair->division_id]);

        $cycles = PerformanceCycle::query()->whereKey($pairs->pluck('cycle')->unique()->all())
            ->orderByDesc('year')->orderByDesc('quarter')->get()
            ->map(static fn (PerformanceCycle $cycle): array => [
                'id'           => $cycle->id,
                'label'        => $cycle->period()->label(),
                'status'       => $cycle->status->value,
                'status_label' => $cycle->status->label(),
            ])->values()->all();
        $divisionIds = $pairs->when($cycleId !== null, static fn ($all) => $all->where('cycle', $cycleId))
            ->pluck('division')->filter()->unique()->all();
        $divisions = Department::withTrashed()->whereKey($divisionIds)->orderBy('name')->get(['id', 'name'])
            ->map(static fn (Department $unit): array => ['id' => $unit->id, 'name' => $unit->name])->values()->all();

        return ['cycles' => $cycles, 'divisions' => $divisions];
    }

    /**
     * What an entry list holds for this user. The manager's parts: still to
     * enter, those passed up included, or those this user submitted. HR's:
     * still to enter, or submitted among those this user may read.
     *
     * @return Builder<PerformanceEvaluation>
     */
    private function reach(User $user, string $view, bool $submitted): Builder
    {
        if ($view === EvaluationsIndexRequest::HR_ENTRY) {
            return $submitted
                ? $this->people->readable($user, EvaluationPart::Hr)->whereNotNull('hr_submitted_at')
                : $this->people->enterable($user, EvaluationPart::Hr)->whereNull('hr_submitted_at');
        }

        return $submitted
            ? PerformanceEvaluation::query()->whereNotNull('manager_submitted_at')->where('manager_submitted_by', $user->employee?->id ?? 0)
            : $this->people->enterable($user, EvaluationPart::Manager)->whereNull('manager_submitted_at');
    }

    /**
     * Who submitted the page's parts, read once.
     *
     * @param  LengthAwarePaginator<int, PerformanceEvaluation>  $page
     * @return array<int, Employee>
     */
    private function submitters(LengthAwarePaginator $page, EvaluationPart $part): array
    {
        $ids = $page->getCollection()->map(static fn (PerformanceEvaluation $evaluation): ?int => $evaluation->submittedBy($part))->filter()->unique()->all();

        return $ids === [] ? [] : Employee::withTrashed()->findMany($ids)->keyBy('id')->all();
    }

    /**
     * What waits on this user's decision, the longest waiting first.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function awaiting(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        $steps = $this->steps->awaiting($user);

        return $this->filtered($this->waitingOn($steps), $filters)->with('reviewRequest')
            ->orderBy('status_since')->orderBy('id')->paginate($perPage)
            ->through(fn (PerformanceEvaluation $evaluation): array => $this->presenter->heading($evaluation) + [
                'step'   => $steps[$evaluation->id],
                'since'  => ($evaluation->status === EvaluationStatus::Published ? $evaluation->reviewRequest->updated_at : $evaluation->status_since)->toIso8601String(),
                'result' => $evaluation->result,
                'band'   => $evaluation->band?->value,
            ]);
    }

    /**
     * @param  array<int, string>  $steps  evaluation id → the step, of `EvaluationSteps::awaiting()`
     * @return Builder<PerformanceEvaluation>
     */
    private function waitingOn(array $steps): Builder
    {
        return PerformanceEvaluation::query()->whereKey(array_keys($steps));
    }

    /**
     * Every evaluation this user may open.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function unit(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        $page = $this->ordered($this->filtered($this->readers->openable($user), $filters)
            ->when($filters['status'] ?? null, static fn (Builder $q, mixed $status) => $q->where('status', (int) $status)))->with('currentVersion')->paginate($perPage);
        $seen = array_fill_keys($this->readers->seesWork($user)->whereKey($page->getCollection()->modelKeys())->pluck('id')->all(), true);

        return $page->through(fn (PerformanceEvaluation $evaluation): array => $this->presenter->heading($evaluation) + [
            'status'       => $evaluation->status->value,
            'status_label' => $evaluation->status->label(),
            'result'       => $this->shown($evaluation, isset($seen[$evaluation->id]))?->result,
            'band'         => $this->shown($evaluation, isset($seen[$evaluation->id]))?->band?->value,
        ]);
    }

    /** The work for whoever sees it; for the rest what was approved. */
    private function shown(PerformanceEvaluation $evaluation, bool $seesWork): PerformanceEvaluation|PerformanceEvaluationVersion|null
    {
        return $seesWork ? $evaluation : $evaluation->standing();
    }

    /**
     * @param  array<int, Employee>  $submitters
     * @return array<string, mixed>
     */
    private function row(PerformanceEvaluation $evaluation, EvaluationPart $part, array $submitters): array
    {
        return $this->presenter->heading($evaluation) + [
            'has_draft'    => ! $evaluation->isSubmitted($part) && $evaluation->scores->where('part', $part)->isNotEmpty(),
            'submitted_at' => $evaluation->submittedAt($part)?->toIso8601String(),
            'submitted_by' => EmployeeStub::from($submitters[$evaluation->submittedBy($part) ?? 0] ?? null),
        ];
    }

    /** @return list<array<string, mixed>> the days themselves are the part's own screen's */
    private function scores(PerformanceEvaluation $evaluation, ?Proposal $attendance): array
    {
        $criteria = $this->presenter->criteria($evaluation, EvaluationPart::Hr, $attendance === null ? [] : [Criterion::Attendance->value => $attendance]);

        return array_map(static function (array $row): array {
            unset($row['figures']['days']);

            return $row;
        }, $criteria);
    }

    /**
     * @param  Builder<PerformanceEvaluation>  $query
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, PerformanceEvaluation>
     */
    private function page(Builder $query, EvaluationPart $part, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->ordered($this->filtered($query, $filters))
            ->with(['scores' => static fn ($scores) => $scores->where('part', $part)])
            ->paginate($perPage);
    }

    /**
     * With what a row shows.
     *
     * @param  Builder<PerformanceEvaluation>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<PerformanceEvaluation>
     */
    private function filtered(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['cycle_id'] ?? null, static fn (Builder $q, mixed $id) => $q->where('cycle_id', (int) $id))
            ->when($filters['division_id'] ?? null, static fn (Builder $q, mixed $id) => $q->where('division_id', (int) $id))
            ->when(trim((string) ($filters['search'] ?? '')), static fn (Builder $q, string $term) => $q
                ->whereHas('employee', static fn (Builder $employee) => $employee->where(static function (Builder $any) use ($term): void {
                    foreach (['first_name', 'middle_name', 'last_name', 'employee_number'] as $column) {
                        SearchTerm::orWhere($any, $column, $term);
                    }
                })))
            ->with(['cycle.extensions', 'cycle.ruleVersion', 'templateVersion', 'employee', 'department', 'jobTitle']);
    }

    /**
     * @param  Builder<PerformanceEvaluation>  $query
     * @return Builder<PerformanceEvaluation>
     */
    private function ordered(Builder $query): Builder
    {
        return $query->orderByDesc('cycle_id')->orderBy('division_id')->orderBy('department_id')->orderBy('employee_id');
    }
}
