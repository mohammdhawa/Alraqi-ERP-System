<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Documents\Services\HrSenders;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\CyclePerson;
use App\Modules\Performance\Support\QuarterFigures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Starting a cycle's entry (evaluation design §7, §7.1): one evaluation for
 * each person it covers, holding everything that could move later, or closed
 * at once with the reason none is issued.
 *
 * Under the cycle's lock, which an edit of its units, a deletion and a change
 * of the versions it may use all take too: two starts make one set.
 */
class CycleStart
{
    public function __construct(
        private readonly AttendanceCalendar $calendar,
        private readonly CyclePeople $people,
        private readonly QuarterDays $days,
        private readonly PerformanceVersions $versions,
        private readonly HrSenders $hr,
    ) {}

    public function start(PerformanceCycle $cycle): PerformanceCycle
    {
        return DB::transaction(function () use ($cycle): PerformanceCycle {
            $cycle = PerformanceCycle::query()->lockForUpdate()->findOrFail($cycle->getKey());
            $today = $this->calendar->today();

            if ($cycle->status !== CycleStatus::Open) {
                throw new PerformanceException('بدأ إدخال هذه الدورة من قبل.');
            }
            if ($today <= $cycle->ends_on->toDateString()) {
                throw new PerformanceException('لا يبدأ التقييم قبل انتهاء الربع.');
            }

            $people = $this->people->for($cycle);
            if ($people->isEmpty()) {
                throw new PerformanceException('لا موظفين في هذه الدورة.');
            }

            $quarter = $cycle->period();
            $ruleVersion = $this->versions->ruleVersionFor($quarter);
            $rules = $ruleVersion->rules();
            $figures = $this->days->for($people, $quarter);
            $hrManagerId = $this->hr->hrUnit()?->manager_id;
            $templates = [];
            $rows = [];
            $now = now();

            foreach ($people as $id => $person) {
                $reason = $this->reasonNotIssued($person, $figures[$id], $rules->minDayShare);
                $templates[$person->jobTitleId ?? 0] ??= $this->versions->templateVersionFor($person->jobTitleId, $quarter)->id;

                $rows[] = [
                    'cycle_id'            => $cycle->id,
                    'employee_id'         => $id,
                    'department_id'       => $person->departmentId,
                    'division_id'         => $person->divisionId,
                    'job_title_id'        => $person->jobTitleId,
                    'evaluator_id'        => $person->evaluatorId,
                    'whole'               => $hrManagerId !== null && (int) $hrManagerId === $id,
                    'template_version_id' => $templates[$person->jobTitleId ?? 0],
                    'status'              => ($reason === null ? EvaluationStatus::Entry : EvaluationStatus::NotIssued)->value,
                    'not_issued_reason'   => $reason?->value,
                    'employed_from'       => $person->from,
                    'employed_to'         => $person->to,
                    'scheduled_days'      => $figures[$id]->scheduled,
                    'leave_days'          => $figures[$id]->leave,
                    'work_share'          => $figures[$id]->share(),
                    'status_since'        => $now,
                    'created_at'          => $now,
                    'updated_at'          => $now,
                ];
            }

            foreach (array_chunk($rows, 200) as $chunk) {
                PerformanceEvaluation::query()->insert($chunk);
            }

            $evaluated = array_filter($rows, static fn (array $row): bool => $row['status'] === EvaluationStatus::Entry->value);
            $cycle->update([
                'status'           => $evaluated === [] ? CycleStatus::Completed : CycleStatus::Entry,
                'rule_version_id'  => $ruleVersion->id,
                'entry_started_at' => $now,
                'entry_due_on'     => CarbonImmutable::parse($today)->addDays($rules->entryDays)->toDateString(),
            ]);

            return $cycle;
        });
    }

    /** The first reason that applies (plan F9), or null: they are evaluated. */
    private function reasonNotIssued(CyclePerson $person, QuarterFigures $figures, int $minDayShare): ?NotIssuedReason
    {
        return match (true) {
            $person->employee->status === EmployeeStatus::Suspended => NotIssuedReason::Suspended,
            $person->evaluatorId === null                           => NotIssuedReason::NoManager,
            ! $figures->meets($minDayShare)                         => NotIssuedReason::NotEnoughDays,
            default                                                 => null,
        };
    }
}
