<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Enums\ReviewState;
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceEvaluationVersion;
use App\Modules\Performance\Models\PerformanceScore;
use App\Modules\Performance\Models\ReviewRequest;
use App\Modules\Performance\Support\EvaluationResult;
use App\Modules\Performance\Support\PartCriteria;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The employee's request that their result be looked at again (evaluation
 * design §11.3): the manager above whoever evaluated them decides, HR's
 * manager confirms, and the result never falls. Nothing of a change is
 * published, or told to the employee, before it closes.
 */
class ReviewRequests
{
    public function __construct(
        private readonly EvaluationSteps $steps,
        private readonly Publication $publication,
        private readonly AttendanceCalendar $calendar,
        private readonly PerformanceNotifier $notifier,
    ) {}

    /** @param  PerformanceEvaluation  $evaluation  the caller's own */
    public function ask(PerformanceEvaluation $evaluation, User $user, string $reason): PerformanceEvaluation
    {
        return DB::transaction(function () use ($evaluation, $user, $reason): PerformanceEvaluation {
            $evaluation = $this->lock($evaluation);
            $version = $evaluation->standing();

            if ($version === null) {
                throw new PerformanceException(MyEvaluations::NOT_ISSUED);
            }
            if ($evaluation->reviewRequest !== null) {
                throw new PerformanceException('طلبت مراجعة هذا التقييم من قبل.');
            }
            if ($this->calendar->today() > $this->until($evaluation, $version)) {
                throw new PerformanceException('انتهت مهلة طلب المراجعة.');
            }

            $evaluation->reviewRequest()->create(['version_id' => $version->id, 'reason' => $reason, 'state' => ReviewState::Deciding]);
            $evaluation->record(PerformanceEventType::ReviewRequested, $user, ['reason' => $reason]);
            // One asked while the evaluation is worked on again is taken as any
            // other, so nothing is told by it, and `Publication` passes it on
            // with the result that comes.
            if ($evaluation->status === EvaluationStatus::Published) {
                $this->notifier->reviewRequested($evaluation, $this->steps->reviewDeciders(collect([$evaluation]))[$evaluation->id]);
            }

            return $evaluation->unsetRelation('reviewRequest');
        });
    }

    /**
     * Uphold the result, or change scores of either part, each with its
     * reason. Nothing is written to the evaluation before it closes.
     *
     * @param  array<string, array<int, array{score: int, reason: string}>>  $scores  part → criterion
     */
    public function decide(PerformanceEvaluation $evaluation, User $user, bool $change, string $reason, array $scores = []): ReviewRequest
    {
        return DB::transaction(function () use ($evaluation, $user, $change, $reason, $scores): ReviewRequest {
            [$evaluation, $request] = $this->held($evaluation, $user, ReviewState::Deciding);
            $decided = $change ? $this->decided($evaluation, $scores) : null;

            $request->update([
                'changed' => $change, 'decision_reason' => $reason, 'decided_by' => $user->id, 'decided_at' => now(),
                'decided_scores' => $decided['scores'] ?? null, 'decided_result' => $decided['result'] ?? null,
                'state'          => ReviewState::Confirming,
            ]);
            $evaluation->record(PerformanceEventType::ReviewDecided, $user, ['reason' => $reason, 'changed' => $change]);

            if (! $this->steps->needsConfirming($evaluation, $user->employee?->id)) {
                $this->close($evaluation, $request, $user);
            }

            return $request;
        });
    }

    public function confirm(PerformanceEvaluation $evaluation, User $user): ReviewRequest
    {
        return DB::transaction(function () use ($evaluation, $user): ReviewRequest {
            [$evaluation, $request] = $this->held($evaluation, $user, ReviewState::Confirming);
            $request->confirmed_by = $user->id;
            $evaluation->record(PerformanceEventType::ReviewConfirmed, $user);
            $this->close($evaluation, $request, $user);

            return $request;
        });
    }

    /** To be decided again, with a note. */
    public function sendBack(PerformanceEvaluation $evaluation, User $user, string $note): ReviewRequest
    {
        return DB::transaction(function () use ($evaluation, $user, $note): ReviewRequest {
            [$evaluation, $request] = $this->held($evaluation, $user, ReviewState::Confirming);
            $request->update(['state' => ReviewState::Deciding, 'sent_back_note' => $note]);
            $evaluation->record(PerformanceEventType::ReviewSentBack, $user, ['reason' => $note]);
            $this->notifier->reviewRequested($evaluation, $this->steps->reviewDeciders(collect([$evaluation]))[$evaluation->id], sentBack: true);

            return $request;
        });
    }

    /**
     * Those decided that nobody is left to confirm: the post fell vacant, or
     * went to the one who asked (plan H14).
     *
     * @return int how many closed
     */
    public function settleAll(): int
    {
        $closed = 0;

        foreach (ReviewRequest::query()->where('state', ReviewState::Confirming)->orderBy('id')->get() as $waiting) {
            $closed += DB::transaction(function () use ($waiting): int {
                $evaluation = $this->lock($waiting->evaluation);
                $request = $evaluation->reviewRequest;
                $decider = $request?->decider;
                if ($request?->state !== ReviewState::Confirming || $decider === null || $this->steps->needsConfirming($evaluation, $decider->employee_id)) {
                    return 0;
                }
                $this->close($evaluation, $request, $decider);

                return 1;
            });
        }

        return $closed;
    }

    /** @return array{decide_review: bool, confirm_review: bool} */
    public function abilities(PerformanceEvaluation $evaluation, User $user): array
    {
        $holds = $this->holds($evaluation, $user);

        return [
            'decide_review'  => $holds && $evaluation->reviewRequest->state === ReviewState::Deciding,
            'confirm_review' => $holds && $evaluation->reviewRequest->state === ReviewState::Confirming,
        ];
    }

    /** @return ?array<string, mixed> all of it, for whoever opens the evaluation; null once the result it led to is withdrawn */
    public function present(PerformanceEvaluation $evaluation): ?array
    {
        $asked = $evaluation->reviewRequest?->version->number;
        if ($asked !== null && $evaluation->versions()->where('number', '>=', $asked)->whereNotNull('withdrawn_at')->exists()) {
            return null;
        }

        $request = $evaluation->reviewRequest?->loadMissing([
            'version', 'decider.employee' => static fn ($query) => $query->withTrashed(), 'confirmer.employee' => static fn ($query) => $query->withTrashed(),
        ]);

        return $request === null ? null : [
            ...$this->outcome($request),
            'state_label'     => $request->state->label(),
            'reason'          => $request->reason,
            'requested_at'    => $request->created_at?->toIso8601String(),
            'version'         => $request->version->number,
            'decision_reason' => $request->decision_reason,
            'decided_scores'  => $request->decided_scores ?? [],
            'decided_by'      => EmployeeStub::from($request->decider?->employee),
            'decided_at'      => $request->decided_at?->toIso8601String(),
            'sent_back_note'  => $request->sent_back_note,
            'confirmed_by'    => EmployeeStub::from($request->confirmer?->employee),
            'closed_at'       => $request->closed_at?->toIso8601String(),
        ];
    }

    /** @return array{state: int, changed: ?bool, result: string, band: int} the result as decided, or as it stood */
    public function outcome(ReviewRequest $request): array
    {
        $result = $request->decided_result ?? $request->version->result;

        return ['state' => $request->state->value, 'changed' => $request->changed, 'result' => $result, 'band' => Band::of((float) $result)->value];
    }

    /** @return ?array{can_request: bool, until: string, state: ?string, changed: ?bool} what the employee is told, no more */
    public function forEmployee(PerformanceEvaluation $evaluation): ?array
    {
        $version = $evaluation->standing();
        if ($version === null) {
            return null;
        }
        $request = $evaluation->reviewRequest;
        $until = $this->until($evaluation, $version);

        return [
            'can_request' => $request === null && $this->calendar->today() <= $until,
            'until'       => $until,
            'state'       => $request === null ? null : ($request->isOpen() ? 'open' : 'closed'),
            'changed'     => $request?->isOpen() === false ? $request->changed : null,
        ];
    }

    /** The last day to ask about this version, that day included. */
    private function until(PerformanceEvaluation $evaluation, PerformanceEvaluationVersion $version): string
    {
        return $version->approved_at->copy()->setTimezone($this->calendar->timezone())
            ->addDays($evaluation->cycle->ruleVersion->rules()->reviewRequestDays)->toDateString();
    }

    /**
     * What the scores given would make it: only those that differ, checked,
     * and the result with them.
     *
     * @param  array<string, array<int, array{score: int, reason: string}>>  $given
     * @return array{scores: list<array{part: string, criterion: int, was: ?int, score: int, reason: string}>, result: float}
     */
    private function decided(PerformanceEvaluation $evaluation, array $given): array
    {
        $rows = $evaluation->scores()->get();
        $errors = $scores = [];

        foreach (EvaluationPart::cases() as $part) {
            $asked = array_map(static fn (Criterion $criterion): int => $criterion->value, PartCriteria::for($evaluation, $part));
            foreach ($given[$part->key()] ?? [] as $number => $entered) {
                $row = $rows->where('part', $part)->first(static fn (PerformanceScore $score): bool => $score->criterion->value === (int) $number);
                if (! in_array((int) $number, $asked, true) || $row === null) {
                    $errors["scores.{$part->key()}.{$number}"] = 'هذا المعيار ليس في هذا الجزء.';
                } elseif ($row->criterion === Criterion::Tasks && $row->not_available) {
                    $errors["scores.{$part->key()}.{$number}"] = 'لا درجة لهذا المعيار: المهام أقل من الحد.';
                } elseif ($row->score !== (int) $entered['score']) {
                    $scores[] = ['part' => $part->key(), 'criterion' => (int) $number, 'was' => $row->score, 'score' => (int) $entered['score'], 'reason' => $entered['reason']];
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($scores === []) {
            throw new PerformanceException('لم تتغيّر أي درجة.');
        }

        $result = EvaluationResult::columns($evaluation, self::applied($rows, $scores))['result'];
        if ($result === null || $result < (float) $evaluation->result) {
            throw new PerformanceException('طلب المراجعة لا يخفض النتيجة.');
        }

        return ['scores' => $scores, 'result' => $result];
    }

    /**
     * @param  Collection<int, PerformanceScore>  $rows
     * @param  list<array{part: string, criterion: int, was: ?int, score: int, reason: string}>  $scores
     * @return Collection<int, PerformanceScore> the rows with them, unsaved
     */
    private static function applied(Collection $rows, array $scores): Collection
    {
        foreach ($scores as $changed) {
            $rows->first(static fn (PerformanceScore $row): bool => $row->part->key() === $changed['part'] && $row->criterion->value === $changed['criterion'])
                ?->fill(['score' => $changed['score'], 'not_available' => false, 'reason' => $changed['reason']]);
        }

        return $rows;
    }

    /** Final: a change is written and published as a version of its own (evaluation design §11.6). */
    private function close(PerformanceEvaluation $evaluation, ReviewRequest $request, User $by): void
    {
        if ($request->changed) {
            $rows = self::applied($evaluation->scores()->get(), $request->decided_scores);
            $decider = $request->decider?->employee_id;
            $rows->filter(static fn (PerformanceScore $row): bool => $row->isDirty())
                ->each(static fn (PerformanceScore $row) => $row->fill(['entered_by' => $decider])->save());
            $evaluation->update(EvaluationResult::columns($evaluation, $rows));
            $this->publication->publish($evaluation, VersionOrigin::Review, $by);
        }

        $request->fill(['state' => ReviewState::Closed, 'closed_at' => now()])->save();
        $evaluation->unsetRelation('reviewRequest');
        $this->notifier->reviewDecided($evaluation);
    }

    /** @return array{PerformanceEvaluation, ReviewRequest} under their lock, waiting on this user in that state */
    private function held(PerformanceEvaluation $evaluation, User $user, ReviewState $state): array
    {
        $evaluation = $this->lock($evaluation);

        if ($evaluation->reviewRequest?->state !== $state || ! $this->holds($evaluation, $user)) {
            throw PerformanceException::forbidden(EvaluationRoute::NOT_YOURS);
        }

        return [$evaluation, $evaluation->reviewRequest];
    }

    private function holds(PerformanceEvaluation $evaluation, User $user): bool
    {
        $me = $user->employee?->id;

        return $me !== null && $me !== (int) $evaluation->employee_id
            && $evaluation->status === EvaluationStatus::Published && $evaluation->reviewRequest?->isOpen() === true
            && $me === $this->steps->reviewHolders(collect([$evaluation]))[$evaluation->id];
    }

    private function lock(PerformanceEvaluation $evaluation): PerformanceEvaluation
    {
        return PerformanceEvaluation::query()->lockForUpdate()->findOrFail($evaluation->getKey());
    }
}
