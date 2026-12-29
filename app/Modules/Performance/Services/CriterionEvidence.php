<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Documents\Enums\DocumentKind;
use App\Modules\Documents\Models\Document;
use App\Modules\HR\Enums\WarningCriterion;
use App\Modules\HR\Models\EmployeeWarning;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\PartCriteria;
use App\Modules\Tasks\Services\TaskPerformance;

/**
 * What each criterion is judged by beside its figures (evaluation design
 * §5.1), read live. It never changes a score by itself: a warning is shown,
 * and a document the employee refused is their right.
 */
class CriterionEvidence
{
    public function __construct(private readonly TaskPerformance $tasks) {}

    /** @return array<int, array<int, array<string, mixed>>> by criterion number; only those with a source here */
    public function for(PerformanceEvaluation $evaluation, EvaluationPart $part): array
    {
        $asked = PartCriteria::for($evaluation, $part);
        $evidence = [];

        if (in_array(Criterion::Conduct, $asked, true)) {
            $evidence[Criterion::Conduct->value] = $this->warnings($evaluation, WarningCriterion::Conduct);
        }
        if (in_array(Criterion::Safety, $asked, true)) {
            $evidence[Criterion::Safety->value] = $this->warnings($evaluation, WarningCriterion::Safety);
        }
        if (in_array(Criterion::HumanResources, $asked, true)) {
            $evidence[Criterion::HumanResources->value] = $this->documents($evaluation);
        }
        if (array_intersect([Criterion::Tasks->value, Criterion::Quality->value], array_column($asked, 'value')) !== []) {
            $tasks = collect($this->tasks->evidence($evaluation->employee_id, $evaluation->employed_from->toDateString(), $evaluation->employed_to->toDateString()));
            // Those awaiting a review first (§8.2): they count as not done until it.
            $evidence[Criterion::Tasks->value] = $tasks->sortByDesc('pending_review')->values()->all();
            $evidence[Criterion::Quality->value] = $tasks->where('returns', '>', 0)->values()->all();
        }

        return $evidence;
    }

    /**
     * Type, date and number, never HR's notes on it (§11.7): the evaluator may
     * not hold `hr.warnings.view`.
     *
     * @return array<int, array{type: string, issued_on: ?string, number: ?string}>
     */
    private function warnings(PerformanceEvaluation $evaluation, WarningCriterion $criterion): array
    {
        return EmployeeWarning::query()
            ->where('employee_id', $evaluation->employee_id)
            ->whereHas('warningType', static fn ($type) => $type->where('criterion', $criterion))
            ->whereDate('issued_on', '>=', $evaluation->cycle->starts_on->toDateString())
            ->whereDate('issued_on', '<=', $evaluation->cycle->ends_on->toDateString())
            ->orderBy('issued_on')->orderBy('id')->get()
            ->map(static fn (EmployeeWarning $warning): array => [
                'type' => $warning->type, 'issued_on' => $warning->issued_on?->toDateString(), 'number' => $warning->number,
            ])->all();
    }

    /** @return array<int, array{title: string, sent_at: ?string, status: int, status_label: string}> */
    private function documents(PerformanceEvaluation $evaluation): array
    {
        return Document::query()
            ->where('kind', DocumentKind::ToEmployee)->where('recipient_id', $evaluation->employee_id)
            ->whereDate('sent_at', '>=', $evaluation->cycle->starts_on->toDateString())
            ->whereDate('sent_at', '<=', $evaluation->cycle->ends_on->toDateString())
            ->orderBy('sent_at')->orderBy('id')->get()
            ->map(static fn (Document $document): array => [
                'title'  => $document->title, 'sent_at' => $document->sent_at?->toIso8601String(),
                'status' => $document->status->value, 'status_label' => $document->status->label(),
            ])->all();
    }
}
