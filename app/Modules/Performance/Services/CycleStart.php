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
use App\Modules\Performance\Support\Quarter;
use App\Modules\Performance\Support\QuarterFigures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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
            $forms = $this->forms($people, $quarter);
            $rows = [];
            $now = now();

            foreach ($people as $id => $person) {
                $reason = self::reasonNotIssued($person, $figures[$id], $rules->minDayShare);

                $rows[] = [
                    'cycle_id'          => $cycle->id,
                    'employee_id'       => $id,
                    ...self::place($person),
                    ...$forms[$id],
                    ...self::days($person, $figures[$id]),
                    'status'            => ($reason === null ? EvaluationStatus::Entry : EvaluationStatus::NotIssued)->value,
                    'not_issued_reason' => $reason?->value,
                    'status_since'      => $now,
                    'created_at'        => $now,
                    'updated_at'        => $now,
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

    /** @return array<string, ?int> where they count, and who evaluates them */
    public static function place(CyclePerson $person): array
    {
        return ['department_id' => $person->departmentId, 'as_manager' => $person->asManager, 'division_id' => $person->divisionId, 'evaluator_id' => $person->evaluatorId];
    }

    /** @return array<string, mixed> their days in the quarter */
    public static function days(CyclePerson $person, QuarterFigures $figures): array
    {
        return [
            'employed_from'  => $person->from,
            'employed_to'    => $person->to,
            'scheduled_days' => $figures->scheduled,
            'leave_days'     => $figures->leave,
            'work_share'     => $figures->share(),
        ];
    }

    /**
     * What each is scored on: their job title's weights, and for HR's manager
     * one part only (plan G7).
     *
     * @param  Collection<int, CyclePerson>  $people  by employee id
     * @return array<int, array{job_title_id: ?int, template_version_id: int, whole: bool}>
     */
    public function forms(Collection $people, Quarter $quarter): array
    {
        $hrManagerId = $this->hr->hrUnit()?->manager_id;
        $templates = $forms = [];

        foreach ($people as $id => $person) {
            $templates[$person->jobTitleId ?? 0] ??= $this->versions->templateVersionFor($person->jobTitleId, $quarter)->id;
            $forms[$id] = [
                'job_title_id'        => $person->jobTitleId,
                'template_version_id' => $templates[$person->jobTitleId ?? 0],
                'whole'               => $hrManagerId !== null && (int) $hrManagerId === $id,
            ];
        }

        return $forms;
    }

    /** The first reason that applies (plan F9), or null: they are evaluated. */
    public static function reasonNotIssued(CyclePerson $person, QuarterFigures $figures, int $minDayShare): ?NotIssuedReason
    {
        return match (true) {
            $person->employee->status === EmployeeStatus::Suspended => NotIssuedReason::Suspended,
            $person->evaluatorId === null                           => NotIssuedReason::NoManager,
            ! $figures->meets($minDayShare)                         => NotIssuedReason::NotEnoughDays,
            default                                                 => null,
        };
    }
}
