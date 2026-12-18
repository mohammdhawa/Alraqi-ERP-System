<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services\Reports;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\CriterionScores;
use App\Modules\Performance\Support\ReportPeriod;
use App\Modules\Performance\Support\ResultRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The evaluations a report reads, one row each (evaluation design §13; plan
 * R3, R5, R7): results only from the version that stands, with the figures
 * kept in it. What is worked on again is not read until approved anew.
 */
class ResultRows
{
    public function __construct(private readonly ReportReach $reach) {}

    /**
     * By quarter, إدارة, unit and employee.
     *
     * @param  array<string, mixed>  $filters  `department_id` (and its subtree), `employee_id`
     * @return Collection<int, ResultRow>
     */
    public function for(User $user, ReportPeriod $period, array $filters = []): Collection
    {
        $evaluations = $this->reach->evaluations($user)
            ->whereHas('cycle', static fn (Builder $cycle) => $cycle->where('year', $period->year)
                ->when($period->quarter !== null, static fn (Builder $one) => $one->where('quarter', $period->quarter)))
            ->when(isset($filters['employee_id']), static fn (Builder $query) => $query->where('employee_id', (int) $filters['employee_id']))
            ->when(isset($filters['department_id']), static fn (Builder $query) => $query->whereIn('department_id', Department::subtreeIds([(int) $filters['department_id']])))
            ->with([
                'currentVersion', 'employee', 'department', 'division', 'cycle',
                'events' => static fn ($events) => $events->whereIn('type', [PerformanceEventType::Reopened, PerformanceEventType::NotIssued]),
            ])
            ->get();

        return $evaluations
            ->sort(static fn (PerformanceEvaluation $a, PerformanceEvaluation $b): int => [$a->cycle->year, $a->cycle->quarter, $a->division_id ?? 0, $a->department_id ?? 0, $a->employee_id]
                <=> [$b->cycle->year, $b->cycle->quarter, $b->division_id ?? 0, $b->department_id ?? 0, $b->employee_id])
            ->map(static fn (PerformanceEvaluation $evaluation): ResultRow => self::row($evaluation))
            ->values();
    }

    private static function row(PerformanceEvaluation $evaluation): ResultRow
    {
        $base = [
            'evaluationId' => $evaluation->id,
            'employee'     => $evaluation->employee,
            'unit'         => $evaluation->department,
            'division'     => $evaluation->division,
            'quarter'      => $evaluation->cycle->period(),
        ];
        $version = $evaluation->standing();

        if ($version === null) {
            $closed = $evaluation->status === EvaluationStatus::NotIssued || $evaluation->events->contains('type', PerformanceEventType::Reopened);

            return new ResultRow(...$base, state: $closed ? ResultRow::NOT_ISSUED : ResultRow::PENDING, notIssuedReason: $closed ? self::reasonOf($evaluation) : null);
        }

        $kept = $version->snapshot;
        $attendance = CriterionScores::figures($kept, Criterion::Attendance->value);
        $tasks = CriterionScores::figures($kept, Criterion::Tasks->value);

        return new ResultRow(
            ...$base,
            state: ResultRow::ISSUED,
            result: (float) $version->result,
            band: $version->band,
            criteria: CriterionScores::of($kept),
            attendance: $attendance === null ? null : [
                'scheduled_days'    => $kept['scheduled_days'] ?? null,
                'leave_days'        => $kept['leave_days'] ?? null,
                'absences'          => (int) $attendance['absences'],
                'late'              => (int) $attendance['late'],
                'early'             => (int) $attendance['early'],
                'missing_checkouts' => (int) $attendance['missing_checkouts'],
            ],
            tasks: $tasks === null ? null : [
                'counted'  => (int) $tasks['counted'],
                'on_time'  => (int) $tasks['on_time'],
                'late'     => (int) $tasks['late'],
                'not_done' => (int) $tasks['not_done'],
            ],
            trainingNeed: $kept['training_need'] ?? null,
        );
    }

    /** Its own while closed; worked on again, the last closing's. */
    private static function reasonOf(PerformanceEvaluation $evaluation): ?NotIssuedReason
    {
        if ($evaluation->status === EvaluationStatus::NotIssued && $evaluation->not_issued_reason !== null) {
            return $evaluation->not_issued_reason;
        }
        $last = $evaluation->events->where('type', PerformanceEventType::NotIssued)->last();

        return NotIssuedReason::tryFrom((int) ($last?->data['reason'] ?? 0));
    }
}
