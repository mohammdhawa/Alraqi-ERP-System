<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceScore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * An evaluation in full, as it stands: what its readers are shown, and what a
 * version keeps (evaluation design §11.6). Names, weights and rules are in it,
 * so a stored one is explained by itself whatever changes later. Only
 * submitted parts: a draft is its writer's.
 */
class EvaluationDetail
{
    /** @return array<string, mixed> */
    public function of(PerformanceEvaluation $evaluation): array
    {
        $evaluation->loadMissing(['cycle.ruleVersion', 'templateVersion', 'department', 'division', 'jobTitle', 'scores']);
        $people = Employee::withTrashed()
            ->whereKey(array_filter([$evaluation->evaluator_id, $evaluation->manager_submitted_by, $evaluation->hr_submitted_by, ...$evaluation->scores->pluck('entered_by')]))
            ->get()->keyBy('id');
        $person = static fn (?int $id): ?array => EmployeeStub::from($people[$id] ?? null);
        $weights = $evaluation->templateVersion->weights();
        $submitted = [];
        foreach (EvaluationPart::cases() as $part) {
            $submitted[$part->key()] = $evaluation->isSubmitted($part)
                ? ['by' => $person($evaluation->submittedBy($part)), 'at' => $evaluation->submittedAt($part)?->toIso8601String()] : null;
        }

        return [
            'unit'           => self::named($evaluation->department),
            'division'       => self::named($evaluation->division),
            'job_title'      => self::named($evaluation->jobTitle),
            'employed_from'  => $evaluation->employed_from->toDateString(),
            'employed_to'    => $evaluation->employed_to->toDateString(),
            'scheduled_days' => $evaluation->scheduled_days,
            'leave_days'     => $evaluation->leave_days,
            'work_share'     => $evaluation->work_share,
            'evaluator'      => $person($evaluation->evaluator_id),
            'submitted'      => $submitted,
            'training_need'  => $evaluation->isSubmitted(EvaluationPart::Manager) ? $evaluation->training_need : null,
            'weights_scored' => $evaluation->weights_scored,
            'result'         => $evaluation->result,
            'band'           => $evaluation->band?->value,
            'band_label'     => $evaluation->band?->label(),
            'rules'          => $evaluation->cycle->ruleVersion->rules()->toArray(),
            'criteria'       => array_values(array_map(static fn (Criterion $criterion): array => [
                'criterion' => $criterion->value,
                'code'      => $criterion->code(),
                'label'     => $criterion->label(),
                'weight'    => $weights[$criterion->value],
                'manager'   => self::side($evaluation, $criterion, EvaluationPart::Manager, $person),
                'hr'        => self::side($evaluation, $criterion, EvaluationPart::Hr, $person),
            ], array_filter(Criterion::cases(), static fn (Criterion $criterion): bool => $weights[$criterion->value] > 0))),
        ];
    }

    /**
     * Put back what `of()` kept: both parts, their scores and the days.
     *
     * @param  array<string, mixed>  $kept
     */
    public function restore(PerformanceEvaluation $evaluation, array $kept): void
    {
        $evaluation->scores()->delete();

        foreach (EvaluationPart::cases() as $part) {
            $submitted = $kept['submitted'][$part->key()];
            $evaluation->fill([
                $part->key().'_submitted_by' => $submitted['by']['id'] ?? null,
                $part->key().'_submitted_at' => $submitted === null ? null : Carbon::parse($submitted['at'])->setTimezone(config('app.timezone')),
            ]);
            foreach ($kept['criteria'] as $criterion) {
                $side = $criterion[$part->key()];
                if ($side !== null) {
                    $evaluation->scores()->create(['criterion' => $criterion['criterion'], 'part' => $part, 'entered_by' => $side['entered_by']['id'] ?? null]
                        + array_intersect_key($side, array_flip(['proposed', 'figures', 'score', 'not_available', 'reason'])));
                }
            }
        }

        $evaluation->fill(array_intersect_key($kept, array_flip(['employed_from', 'employed_to', 'scheduled_days', 'leave_days', 'work_share', 'training_need'])));
        $evaluation->unsetRelation('scores');
    }

    /**
     * @param  callable(?int): ?array<string, mixed>  $person
     * @return ?array<string, mixed>
     */
    private static function side(PerformanceEvaluation $evaluation, Criterion $criterion, EvaluationPart $part, callable $person): ?array
    {
        /** @var Collection<int, PerformanceScore> $scores */
        $scores = $evaluation->scores;
        $row = $evaluation->isSubmitted($part) ? $scores->where('criterion', $criterion)->firstWhere('part', $part) : null;

        return $row === null ? null : [
            'proposed'      => $row->proposed,
            'figures'       => $row->figures,
            'score'         => $row->score,
            'not_available' => $row->not_available,
            'reason'        => $row->reason,
            'entered_by'    => $person($row->entered_by),
        ];
    }

    /** @return array{id: int, name: string}|null */
    private static function named(?Model $model): ?array
    {
        return $model === null ? null : ['id' => (int) $model->getKey(), 'name' => (string) $model->getAttribute('name')];
    }
}
