<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\AttendanceScore;
use App\Modules\Performance\Support\PartCriteria;
use App\Modules\Performance\Support\Proposal;
use App\Modules\Performance\Support\TaskScore;
use App\Modules\Tasks\Services\TaskPerformance;
use Illuminate\Database\Eloquent\Collection as Evaluations;
use Illuminate\Support\Collection;

/**
 * The two scores the system proposes (evaluation design §8): attendance (01)
 * and tasks (03), by the rules the cycle was started with. Read afresh on
 * every call; what a submission stores is `EntryService`'s.
 */
class ProposedScores
{
    public function __construct(
        private readonly QuarterDays $days,
        private readonly TaskPerformance $tasks,
    ) {}

    /** @return array<int, Proposal> by criterion number, for those of the part the system proposes */
    public function for(PerformanceEvaluation $evaluation, EvaluationPart $part): array
    {
        $asked = PartCriteria::for($evaluation, $part);
        $one = collect([$evaluation]);

        return array_filter([
            Criterion::Attendance->value => in_array(Criterion::Attendance, $asked, true) ? $this->attendance($one)[$evaluation->id] : null,
            Criterion::Tasks->value      => in_array(Criterion::Tasks, $asked, true) ? $this->tasks($one)[$evaluation->id] : null,
        ]);
    }

    /**
     * @param  Collection<int, PerformanceEvaluation>  $evaluations
     * @return array<int, Proposal> by evaluation id
     */
    public function attendance(Collection $evaluations): array
    {
        $this->load($evaluations);
        $proposals = [];

        foreach ($this->days->attendanceOf($evaluations) as $id => $figures) {
            $proposals[$id] = new Proposal(
                AttendanceScore::of($figures, $evaluations->firstWhere('id', $id)->cycle->ruleVersion->rules()),
                $figures->toArray(),
            );
        }

        return $proposals;
    }

    /**
     * Over the days each was employed in the quarter (plan G5): those who
     * share them are read together.
     *
     * @param  Collection<int, PerformanceEvaluation>  $evaluations
     * @return array<int, Proposal> by evaluation id
     */
    public function tasks(Collection $evaluations): array
    {
        $this->load($evaluations);
        $proposals = [];
        $periods = $evaluations->groupBy(static fn (PerformanceEvaluation $evaluation): string => $evaluation->employed_from->toDateString().' '.$evaluation->employed_to->toDateString());

        foreach ($periods as $period => $sharing) {
            $rows = $this->tasks->summarise($sharing->pluck('employee_id')->all(), ...explode(' ', (string) $period));

            foreach ($sharing as $evaluation) {
                $row = $rows[$evaluation->employee_id];
                $proposals[$evaluation->id] = new Proposal(
                    score: $row['applicable'] ? TaskScore::of($row['on_time'], $row['late'], $row['counted'], $evaluation->cycle->ruleVersion->rules()) : null,
                    figures: [
                        'counted'        => $row['counted'],
                        'on_time'        => $row['on_time'],
                        'late'           => $row['late'],
                        'not_done'       => $row['not_done'],
                        'pending_review' => $row['pending_review'],
                        'ratio'          => $row['ratio'] === null ? null : round($row['ratio'] * 100, 2),
                    ],
                    applicable: $row['applicable'],
                );
            }
        }

        return $proposals;
    }

    /** @param  Collection<int, PerformanceEvaluation>  $evaluations */
    private function load(Collection $evaluations): void
    {
        Evaluations::make($evaluations->all())->loadMissing(['cycle.ruleVersion', 'employee']);
    }
}
