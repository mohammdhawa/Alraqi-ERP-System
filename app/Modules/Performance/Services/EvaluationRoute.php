<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Enums\ReviewState;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\PartCriteria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of an evaluation's status after entry starts (evaluation
 * design §9.4) but `Publication`, which ends it. Every act is one transaction
 * under a lock on its row.
 */
class EvaluationRoute
{
    public const NOT_YOURS = 'هذا التقييم لا ينتظر قرارك.';

    public function __construct(
        private readonly EvaluationSteps $steps,
        private readonly AttendanceCalendar $calendar,
        private readonly ImprovementPlans $plans,
        private readonly PerformanceNotifier $notifier,
        private readonly Publication $publication,
    ) {}

    /**
     * Review or verification. An overdue review may be moved on by HR's
     * manager, with a reason (plan H5). Verification ends what has too few
     * weights scored, as not issued.
     */
    public function pass(PerformanceEvaluation $evaluation, User $user, ?string $reason = null): PerformanceEvaluation
    {
        return DB::transaction(function () use ($evaluation, $user, $reason): PerformanceEvaluation {
            $evaluation = $this->lock($evaluation);

            if (! $this->isHolder($evaluation, $user)) {
                if (! $this->mayMoveOn($evaluation, $user)) {
                    throw PerformanceException::forbidden(self::NOT_YOURS);
                }
                if (trim((string) $reason) === '') {
                    throw ValidationException::withMessages(['reason' => 'السبب مطلوب.']);
                }
                $evaluation->record(PerformanceEventType::ReviewPassedOn, $user, ['reason' => $reason]);
                $this->moveTo($evaluation, EvaluationStatus::Verification);
            } elseif (trim((string) $reason) !== '') {
                // Meant for an overdue review that someone has made meanwhile.
                throw new PerformanceException('تغيّرت حالة هذا التقييم منذ فتحته. افتحه من جديد.');
            } elseif ($evaluation->status === EvaluationStatus::Review) {
                $evaluation->record(PerformanceEventType::Reviewed, $user);
                $this->moveTo($evaluation, EvaluationStatus::Verification);
            } elseif ($evaluation->status === EvaluationStatus::Verification) {
                $evaluation->record(PerformanceEventType::Verified, $user);
                // A published result is taken back by المدير العام only (plan H10).
                $evaluation->result === null && $evaluation->standing() === null
                    ? $this->close($evaluation, $user)
                    : $this->moveTo($evaluation, EvaluationStatus::Approval);
            } else {
                throw new PerformanceException('يُعتمد هذا التقييم مع دفعة إدارته.');
            }
            $this->settle($evaluation);

            return $evaluation;
        });
    }

    /**
     * Back to entry: the parts named are open again with their scores as a
     * draft, and every step follows anew (evaluation design §9.4).
     *
     * @param  array<int, EvaluationPart>  $parts
     */
    public function returnParts(PerformanceEvaluation $evaluation, User $user, array $parts, string $reason): PerformanceEvaluation
    {
        return DB::transaction(function () use ($evaluation, $user, $parts, $reason): PerformanceEvaluation {
            $evaluation = $this->lock($evaluation);

            if (! $this->isHolder($evaluation, $user)) {
                throw PerformanceException::forbidden(self::NOT_YOURS);
            }
            foreach ($parts as $part) {
                if (PartCriteria::for($evaluation, $part) === []) {
                    throw ValidationException::withMessages(['parts' => 'هذا الجزء غير مطلوب في هذا التقييم.']);
                }
            }

            $from = $evaluation->status;
            $evaluation->supplementary = $evaluation->supplementary || $from === EvaluationStatus::Approval;
            $this->backToEntry($evaluation, $parts);
            $evaluation->record(PerformanceEventType::Returned, $user, [
                'parts' => array_map(static fn (EvaluationPart $part): string => $part->key(), $parts), 'reason' => $reason, 'from' => $from->value,
            ]);

            $this->notifier->returned($evaluation, array_map($evaluation->submittedBy(...), $parts), $reason);

            return $evaluation;
        });
    }

    /**
     * A settled one through the whole route again (`Reopening` says whose and
     * when): both parts are open with their scores as a draft.
     *
     * @param  PerformanceEvaluation  $evaluation  under its lock
     */
    public function reopen(PerformanceEvaluation $evaluation, User $by, string $reason): void
    {
        $evaluation->supplementary = true;
        $this->backToEntry($evaluation, EvaluationPart::cases());
        $evaluation->record(PerformanceEventType::Reopened, $by, ['reason' => $reason]);
    }

    /** @return array<string, bool> what this user may do to it now */
    public function abilities(PerformanceEvaluation $evaluation, User $user): array
    {
        $holder = $this->isHolder($evaluation, $user);
        $movesOn = ! $holder && $this->mayMoveOn($evaluation, $user);

        return [
            'pass'              => $movesOn || ($holder && $evaluation->status !== EvaluationStatus::Approval),
            'pass_needs_reason' => $movesOn,
            'return'            => $holder,
        ];
    }

    /**
     * Too few weights scored: no evaluation is issued.
     *
     * @param  PerformanceEvaluation  $evaluation  under its lock
     * @param  array<string, mixed>  $data
     */
    public function close(PerformanceEvaluation $evaluation, User $by, array $data = []): void
    {
        $this->moveTo($evaluation, EvaluationStatus::NotIssued, NotIssuedReason::NotEnoughCriteria, $by, $data);
    }

    /**
     * A cycle whose every evaluation is published or not issued is complete
     * (evaluation design §7). Looked at once the act is committed, in a
     * transaction that takes the cycle first: of two batches approved at the
     * same moment, the second then sees the first's.
     */
    public function completeCycle(int $cycleId): void
    {
        DB::afterCommit(static fn () => DB::transaction(static function () use ($cycleId): void {
            $cycle = PerformanceCycle::query()->lockForUpdate()->findOrFail($cycleId);

            if ($cycle->status === CycleStatus::Entry
                && $cycle->evaluations()->whereNotIn('status', [EvaluationStatus::Published, EvaluationStatus::NotIssued])->doesntExist()) {
                $cycle->update(['status' => CycleStatus::Completed]);
            }
        }));
    }

    /**
     * Move it past every step nobody should take, as far as it goes: entry
     * once its parts are in, a review that would fall to المدير العام or HR's
     * manager, a verification with no one to make it.
     *
     * @param  PerformanceEvaluation  $evaluation  under its lock
     */
    public function settle(PerformanceEvaluation $evaluation): void
    {
        while (($next = $this->next($evaluation)) !== null) {
            [$status, $skipped] = $next;
            $standing = $evaluation->standing();
            if ($status === EvaluationStatus::NotIssued && $standing !== null) {
                // Only المدير العام takes a published result back (plan H10).
                $this->publication->reinstate($evaluation, $standing);
                $this->completeCycle((int) $evaluation->cycle_id);

                return;
            }
            $this->moveTo($evaluation, $status, $status === EvaluationStatus::NotIssued ? NotIssuedReason::NoManager : null);

            foreach ($skipped as $step) {
                $evaluation->record(PerformanceEventType::StepSkipped, null, ['step' => $step]);
            }
        }
    }

    /**
     * Every evaluation still on the route: a post that changed hands or fell
     * vacant strands none (plan H2). And a cycle with none left, if the act
     * that settled the last did not get to complete it.
     *
     * @return int how many moved
     */
    public function settleAll(): int
    {
        $moved = 0;
        $ids = PerformanceEvaluation::query()->whereNotIn('status', [EvaluationStatus::Published, EvaluationStatus::NotIssued])->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            $moved += DB::transaction(function () use ($id): int {
                $evaluation = $this->lock($id);
                $before = $evaluation->status;
                $this->settle($evaluation);

                return $evaluation->status === $before ? 0 : 1;
            });
        }
        PerformanceCycle::query()->where('status', CycleStatus::Entry)->pluck('id')->each($this->completeCycle(...));

        return $moved;
    }

    /** @return array{EvaluationStatus, list<string>}|null where it goes now, and the steps that skips; null when it waits on someone */
    private function next(PerformanceEvaluation $evaluation): ?array
    {
        if ($evaluation->status->isOver()) {
            return null;
        }
        // Nobody is above them now (plan H2).
        if ((int) $evaluation->employee_id === $this->steps->generalManagerId()) {
            return [EvaluationStatus::NotIssued, []];
        }

        return match ($evaluation->status) {
            EvaluationStatus::Entry => match (true) {
                ! PartCriteria::complete($evaluation) => null,
                $evaluation->whole                    => [EvaluationStatus::Approval, [EvaluationSteps::REVIEW, EvaluationSteps::VERIFICATION]],
                default                               => [EvaluationStatus::Review, []],
            },
            EvaluationStatus::Review       => $this->hasReviewer($evaluation) ? null : [EvaluationStatus::Verification, [EvaluationSteps::REVIEW]],
            EvaluationStatus::Verification => in_array($this->steps->hrManagerId(), [null, (int) $evaluation->employee_id], true)
                ? [EvaluationStatus::Approval, [EvaluationSteps::VERIFICATION]] : null,
            default => null,
        };
    }

    private function lock(PerformanceEvaluation|int $evaluation): PerformanceEvaluation
    {
        return PerformanceEvaluation::query()->lockForUpdate()->findOrFail(is_int($evaluation) ? $evaluation : $evaluation->getKey());
    }

    private function isHolder(PerformanceEvaluation $evaluation, User $user): bool
    {
        $me = $user->employee?->id;

        return $me !== null && $me !== (int) $evaluation->employee_id && $me === $this->steps->holders(collect([$evaluation]))[$evaluation->id];
    }

    /** HR's manager, on another's review that is overdue. */
    private function mayMoveOn(PerformanceEvaluation $evaluation, User $user): bool
    {
        $me = $user->employee?->id;

        return $me !== null && $me !== (int) $evaluation->employee_id && $me === $this->steps->hrManagerId() && $this->steps->isReviewOverdue($evaluation);
    }

    /** @param  array<int, EvaluationPart>  $parts */
    private function backToEntry(PerformanceEvaluation $evaluation, array $parts): void
    {
        foreach ($parts as $part) {
            // Who had submitted it stays: it goes back to them.
            $evaluation->setAttribute($part->key().'_submitted_at', null);
        }
        $evaluation->fill([
            'weights_scored' => null, 'result' => null, 'band' => null,
            'entry_due_on'   => CarbonImmutable::parse($this->calendar->today())->addDays($evaluation->cycle->ruleVersion->rules()->entryDays)->toDateString(),
        ]);
        $this->moveTo($evaluation, EvaluationStatus::Entry);
    }

    private function hasReviewer(PerformanceEvaluation $evaluation): bool
    {
        $above = $this->steps->managerAbove(collect([$evaluation]))[$evaluation->id];

        return ! in_array($above, [null, $this->steps->generalManagerId(), $this->steps->hrManagerId()], true);
    }

    /** @param  array<string, mixed>  $data */
    private function moveTo(PerformanceEvaluation $evaluation, EvaluationStatus $status, ?NotIssuedReason $reason = null, ?User $by = null, array $data = []): void
    {
        $evaluation->update(['status' => $status, 'status_since' => now(), 'not_issued_reason' => $reason]);

        if ($status === EvaluationStatus::NotIssued) {
            $evaluation->record(PerformanceEventType::NotIssued, $by, ['reason' => $reason?->value] + $data);
            $withdrawn = $evaluation->standing();
            if ($withdrawn !== null) {
                $withdrawn->update(['withdrawn_at' => now()]);
                $this->notifier->published($evaluation, first: false);
            }
            // Nobody came to look at it: the right is theirs again.
            $evaluation->reviewRequest()->where('state', '!=', ReviewState::Closed)->delete();
            $this->plans->follow($evaluation, null);
            $this->completeCycle((int) $evaluation->cycle_id);
        }
    }
}
