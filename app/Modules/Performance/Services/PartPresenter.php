<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceScore;
use App\Modules\Performance\Resources\NoteResource;
use App\Modules\Performance\Support\PartCriteria;
use App\Modules\Performance\Support\Proposal;

/**
 * One part as whoever enters it sees it: its criteria, what the system
 * proposes, the evidence, and their draft. Never anything of the other part
 * (evaluation design §9.1).
 */
class PartPresenter
{
    public function __construct(
        private readonly EntryPeople $people,
        private readonly ProposedScores $proposals,
        private readonly CriterionEvidence $evidence,
        private readonly PerformanceNotes $notes,
        private readonly CycleDeadlines $deadlines,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @return array<string, mixed> */
    public function for(PerformanceEvaluation $evaluation, EvaluationPart $part, User $user): array
    {
        $evaluation->loadMissing(['cycle.extensions', 'cycle.ruleVersion', 'templateVersion', 'employee', 'department', 'jobTitle']);
        $submitted = $evaluation->isSubmitted($part);
        $evidence = $this->evidence->for($evaluation, $part);

        return [
            'part'         => $part->key(),
            'submitted'    => $submitted,
            'submitted_at' => $evaluation->submittedAt($part)?->toIso8601String(),
            'submitted_by' => EmployeeStub::from(Employee::withTrashed()->find($evaluation->submittedBy($part))),
            'can_enter'    => ! $submitted && $evaluation->status === EvaluationStatus::Entry && $this->people->mayEnter($evaluation, $part, $user),
            ...$this->heading($evaluation),
            'employed_from' => $evaluation->employed_from->toDateString(),
            'employed_to'   => $evaluation->employed_to->toDateString(),
            'criteria'      => array_map(
                static fn (array $row): array => $row + ['evidence' => $evidence[$row['criterion']] ?? []],
                $this->criteria($evaluation, $part, $submitted ? [] : $this->proposals->for($evaluation, $part)),
            ),
            ...($part === EvaluationPart::Manager ? [
                'training_need' => $evaluation->training_need,
                'notes'         => NoteResource::collection($this->notes->of($evaluation)->get())->resolve(),
            ] : []),
        ];
    }

    /**
     * What the lists show of an evaluation too.
     *
     * @return array<string, mixed>
     */
    public function heading(PerformanceEvaluation $evaluation): array
    {
        $dueOn = $this->deadlines->dueOn($evaluation->cycle, $evaluation->division_id);

        return [
            'id'        => $evaluation->id,
            'cycle'     => ['id' => $evaluation->cycle->id, 'label' => $evaluation->cycle->period()->label()],
            'due_on'    => $dueOn,
            'late'      => $this->calendar->today() > $dueOn,
            'employee'  => EmployeeStub::from($evaluation->employee),
            'unit'      => $evaluation->department === null ? null : ['id' => $evaluation->department->id, 'name' => $evaluation->department->name],
            'job_title' => $evaluation->jobTitle === null ? null : ['id' => $evaluation->jobTitle->id, 'name' => $evaluation->jobTitle->name],
        ];
    }

    /**
     * @param  array<int, Proposal>  $proposals  by criterion number; none for a submitted part, whose rows hold what was proposed then
     * @return list<array<string, mixed>>
     */
    public function criteria(PerformanceEvaluation $evaluation, EvaluationPart $part, array $proposals): array
    {
        $rows = $evaluation->scores->where('part', $part)->keyBy(static fn (PerformanceScore $score): int => $score->criterion->value);
        $weights = $evaluation->templateVersion->weights();
        $submitted = $evaluation->isSubmitted($part);

        return array_map(static function (Criterion $criterion) use ($rows, $weights, $proposals, $submitted): array {
            $row = $rows[$criterion->value] ?? null;
            $proposal = $proposals[$criterion->value] ?? null;

            return [
                'criterion' => $criterion->value,
                'code'      => $criterion->code(),
                'label'     => $criterion->label(),
                'weight'    => $weights[$criterion->value],
                // Submitted, tasks are «غير متاح» only by themselves (§8.2).
                'applicable'    => $submitted ? ! ($criterion === Criterion::Tasks && $row?->not_available) : ($proposal?->applicable ?? true),
                'proposed'      => $submitted ? $row?->proposed : $proposal?->score,
                'figures'       => $submitted ? $row?->figures : $proposal?->figures,
                'score'         => $row?->score,
                'not_available' => (bool) $row?->not_available,
                'reason'        => $row?->reason,
            ];
        }, PartCriteria::for($evaluation, $part));
    }
}
