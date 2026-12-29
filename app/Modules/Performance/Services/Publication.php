<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceEvaluationVersion;
use App\Modules\Performance\Models\PerformanceEvent;
use App\Modules\Tasks\Services\TaskLocks;

/**
 * The only way to a published result (evaluation design §9.6): a version of
 * all that made it, the quarter's tasks locked behind it, and the plan it
 * asks for. Call it inside the act's transaction, the evaluation under its
 * lock.
 */
class Publication
{
    public function __construct(
        private readonly EvaluationDetail $detail,
        private readonly TaskLocks $locks,
        private readonly ImprovementPlans $plans,
        private readonly PerformanceNotifier $notifier,
        private readonly EvaluationSteps $steps,
    ) {}

    public function publish(PerformanceEvaluation $evaluation, VersionOrigin $origin, User $by): PerformanceEvaluationVersion
    {
        // As stored now, not as anyone read it before.
        $evaluation->unsetRelations();
        $last = $evaluation->versions()->first();

        $version = $evaluation->versions()->create([
            'number'         => ($last->number ?? 0) + 1,
            'origin'         => $origin,
            'weights_scored' => $evaluation->weights_scored,
            'result'         => $evaluation->result,
            'band'           => $evaluation->band,
            'snapshot'       => $this->detail->of($evaluation) + ['steps' => $this->steps($evaluation, $last, $by)],
            'approved_by'    => $by->id,
            'approved_at'    => now(),
        ]);

        $this->locks->lockThrough((int) $evaluation->employee_id, $evaluation->cycle->ends_on->toDateString());
        $evaluation->update(['status' => EvaluationStatus::Published, 'status_since' => now(), 'not_issued_reason' => null]);
        $evaluation->unsetRelation('currentVersion');
        $plan = $this->plans->follow($evaluation, (float) $version->result);

        if ($plan !== null) {
            $this->notifier->planOpened($plan);
        }
        // A review's own message tells of its result.
        if ($origin !== VersionOrigin::Review) {
            $this->notifier->published($evaluation, first: $last === null);
            $this->takeUpRequest($evaluation, $version);
        }

        return $version;
    }

    /**
     * End a reopening nobody can finish: the result that stands is whole
     * again, as its version kept it, and the employee is told nothing.
     */
    public function reinstate(PerformanceEvaluation $evaluation, PerformanceEvaluationVersion $version): void
    {
        $this->detail->restore($evaluation, $version->snapshot);
        $evaluation->update([
            'status'         => EvaluationStatus::Published, 'status_since' => now(), 'not_issued_reason' => null,
            'weights_scored' => $version->weights_scored, 'result' => $version->result, 'band' => $version->band,
        ]);
        $evaluation->record(PerformanceEventType::ReopeningEnded, null);
        $this->takeUpRequest($evaluation, $version);
    }

    /** A review asked for while the evaluation was worked on again is of the result now out. */
    private function takeUpRequest(PerformanceEvaluation $evaluation, PerformanceEvaluationVersion $version): void
    {
        $request = $evaluation->reviewRequest()->first();
        if ($request?->isOpen()) {
            $request->update(['version_id' => $version->id]);
            $this->notifier->reviewRequested($evaluation, $this->steps->reviewDeciders(collect([$evaluation]))[$evaluation->id]);
        }
    }

    /**
     * Who took each step since the version before; null for one skipped.
     *
     * @return array<string, ?array<string, mixed>>
     */
    private function steps(PerformanceEvaluation $evaluation, ?PerformanceEvaluationVersion $last, User $by): array
    {
        $events = $evaluation->events()->when($last, static fn ($query) => $query->where('created_at', '>=', $last->approved_at))
            ->with(['actor.employee' => static fn ($query) => $query->withTrashed()])->get();
        $taken = static function (PerformanceEventType ...$types) use ($events): ?array {
            $event = $events->last(static fn (PerformanceEvent $event): bool => in_array($event->type, $types, true));

            return $event === null ? null : self::step($event->actor?->employee, $event->created_at->toIso8601String());
        };

        return [
            'review'       => $taken(PerformanceEventType::Reviewed, PerformanceEventType::ReviewPassedOn),
            'verification' => $taken(PerformanceEventType::Verified),
            'approval'     => self::step($by->employee, now()->toIso8601String()),
        ];
    }

    /** @return array<string, mixed> */
    private static function step(?Employee $employee, string $at): array
    {
        return (EmployeeStub::from($employee) ?? ['id' => null]) + ['at' => $at];
    }
}
