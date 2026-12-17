<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Models\PerformanceEvaluation;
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
        $query = $submitted
            ? PerformanceEvaluation::query()->whereNotNull('manager_submitted_at')->where('manager_submitted_by', $user->employee?->id ?? 0)
            : $this->people->enterable($user, EvaluationPart::Manager)->whereNull('manager_submitted_at');

        return $this->page($query, EvaluationPart::Manager, $filters, $perPage)->through(fn (PerformanceEvaluation $evaluation): array => $this->row($evaluation, EvaluationPart::Manager) + [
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
        $query = $submitted
            ? $this->people->readable($user, EvaluationPart::Hr)->whereNotNull('hr_submitted_at')
            : $this->people->enterable($user, EvaluationPart::Hr)->whereNull('hr_submitted_at');
        $page = $this->page($query, EvaluationPart::Hr, $filters, $perPage);
        $attendance = $submitted ? [] : $this->proposals->attendance($page->getCollection());

        return $page->through(fn (PerformanceEvaluation $evaluation): array => $this->row($evaluation, EvaluationPart::Hr) + [
            'scores' => $this->scores($evaluation, $attendance[$evaluation->id] ?? null),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(PerformanceEvaluation $evaluation, EvaluationPart $part): array
    {
        return $this->presenter->heading($evaluation) + [
            'has_draft'    => ! $evaluation->isSubmitted($part) && $evaluation->scores->where('part', $part)->isNotEmpty(),
            'submitted_at' => $evaluation->submittedAt($part)?->toIso8601String(),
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
        return $query
            ->when($filters['cycle_id'] ?? null, static fn (Builder $q, mixed $id) => $q->where('cycle_id', (int) $id))
            ->when($filters['division_id'] ?? null, static fn (Builder $q, mixed $id) => $q->where('division_id', (int) $id))
            ->when(trim((string) ($filters['search'] ?? '')), static fn (Builder $q, string $term) => $q
                ->whereHas('employee', static fn (Builder $employee) => $employee->where(static function (Builder $any) use ($term): void {
                    foreach (['first_name', 'middle_name', 'last_name', 'employee_number'] as $column) {
                        SearchTerm::orWhere($any, $column, $term);
                    }
                })))
            ->with([
                'cycle.extensions', 'cycle.ruleVersion', 'templateVersion', 'employee', 'department', 'jobTitle',
                'scores' => static fn ($scores) => $scores->where('part', $part),
            ])
            ->orderByDesc('cycle_id')->orderBy('division_id')->orderBy('department_id')->orderBy('employee_id')
            ->paginate($perPage);
    }
}
