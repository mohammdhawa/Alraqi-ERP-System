<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceEvent;
use App\Modules\Performance\Resources\NoteResource;
use App\Modules\Performance\Support\PartCriteria;
use Illuminate\Support\Collection;

/**
 * One evaluation, cut to what its reader may see (evaluation design §10;
 * `EvaluationReaders` says who). `work` is what is on the route now and
 * `published` what was last approved: most readers get only the second.
 */
class EvaluationPresenter
{
    public function __construct(
        private readonly EvaluationReaders $readers,
        private readonly EvaluationDetail $detail,
        private readonly EvaluationRoute $route,
        private readonly PartPresenter $parts,
        private readonly ProposedScores $proposals,
        private readonly CriterionEvidence $evidence,
        private readonly PerformanceNotes $notes,
        private readonly ReviewRequests $reviews,
        private readonly Reopening $reopening,
    ) {}

    /** @return array<string, mixed> */
    public function for(PerformanceEvaluation $evaluation, User $user): array
    {
        if (! $this->readers->openable($user)->whereKey($evaluation->getKey())->exists()) {
            throw PerformanceException::forbidden(EntryPeople::CANNOT_OPEN);
        }

        $evaluation->loadMissing(['cycle.extensions', 'cycle.ruleVersion', 'templateVersion', 'employee', 'department', 'jobTitle']);
        $withheld = $this->readers->withheld($user)->whereKey($evaluation->getKey())->exists();
        $seesWork = ! $withheld && $this->readers->seesWork($user)->whereKey($evaluation->getKey())->exists();
        $version = $evaluation->standing();
        // Worked on again, and not theirs to see: as it was before that.
        $before = ! $withheld && ! $seesWork && ! $evaluation->status->isOver();
        $can = $this->route->abilities($evaluation, $user) + ['reopen' => $this->reopening->mayReopen($evaluation, $user)] + $this->reviews->abilities($evaluation, $user);

        return [
            ...$this->parts->heading($evaluation),
            'status'            => $evaluation->status->value,
            'status_label'      => $evaluation->status->label(),
            'not_issued_reason' => $evaluation->not_issued_reason === null ? null
                : ['value' => $evaluation->not_issued_reason->value, 'label' => $evaluation->not_issued_reason->label()],
            'parts'     => $before ? $this->partsIn($evaluation, $version?->snapshot) : $this->partsOf($evaluation),
            'withheld'  => $withheld,
            'work'      => $seesWork && $evaluation->status !== EvaluationStatus::Published ? $this->detail->of($evaluation) : null,
            'published' => $version === null ? null : [
                'number' => $version->number, 'origin' => $version->origin->label(), 'approved_at' => $version->approved_at->toIso8601String(), 'detail' => $version->snapshot,
            ],
            'moved'     => $evaluation->status === EvaluationStatus::Verification && $can['pass'] ? $this->moved($evaluation) : [],
            'evidence'  => $withheld ? [] : $this->evidence->for($evaluation, EvaluationPart::Manager) + $this->evidence->for($evaluation, EvaluationPart::Hr),
            'notes'     => $withheld ? [] : NoteResource::collection($this->notes->of($evaluation)->get())->resolve(),
            'history'   => $withheld ? [] : $this->history($evaluation, untilReopened: $before),
            'review_request' => $this->reviews->present($evaluation),
            'can'       => $can,
        ];
    }

    /** @return array<string, array<string, mixed>> which parts are in, and no score */
    private function partsOf(PerformanceEvaluation $evaluation): array
    {
        $parts = [];
        foreach (EvaluationPart::cases() as $part) {
            $submitted = $evaluation->isSubmitted($part);
            $parts[$part->key()] = [
                'asked'        => PartCriteria::for($evaluation, $part) !== [],
                'submitted'    => $submitted,
                'submitted_at' => $evaluation->submittedAt($part)?->toIso8601String(),
                'submitted_by' => $submitted ? EmployeeStub::from(Employee::withTrashed()->find($evaluation->submittedBy($part))) : null,
            ];
        }

        return $parts;
    }

    /**
     * The same of the version that stands.
     *
     * @param  ?array<string, mixed>  $kept  its snapshot
     * @return array<string, array<string, mixed>>
     */
    private function partsIn(PerformanceEvaluation $evaluation, ?array $kept): array
    {
        $parts = [];
        foreach (EvaluationPart::cases() as $part) {
            $submitted = $kept['submitted'][$part->key()] ?? null;
            $parts[$part->key()] = [
                'asked'        => PartCriteria::for($evaluation, $part) !== [],
                'submitted'    => $submitted !== null,
                'submitted_at' => $submitted['at'] ?? null,
                'submitted_by' => $submitted['by'] ?? null,
            ];
        }

        return $parts;
    }

    /**
     * The proposed scores that would be different today: whoever verifies
     * sees both, and may return the evaluation (evaluation design §8).
     *
     * @return list<array{criterion: int, proposed: ?int, figures: array<string, mixed>}>
     */
    private function moved(PerformanceEvaluation $evaluation): array
    {
        $moved = [];
        foreach (EvaluationPart::cases() as $part) {
            $rows = $evaluation->scores->where('part', $part);
            foreach ($this->proposals->for($evaluation, $part) as $number => $proposal) {
                $row = $rows->firstWhere('criterion', Criterion::from($number));
                // Loosely: MySQL gives a JSON object's keys back in its own order.
                if ($row !== null && ($row->proposed !== $proposal->score || $row->figures != $proposal->figures)) {
                    $moved[] = ['criterion' => $number, 'proposed' => $proposal->score, 'figures' => $proposal->figures];
                }
            }
        }

        return $moved;
    }

    /** @return list<array<string, mixed>> what happened and why, never a score */
    private function history(PerformanceEvaluation $evaluation, bool $untilReopened): array
    {
        $events = $evaluation->events()->with(['actor.employee' => static fn ($query) => $query->withTrashed()])->get();
        $reopened = $untilReopened ? $events->last(static fn (PerformanceEvent $event): bool => $event->type === PerformanceEventType::Reopened)?->id : null;

        return $events->when($reopened !== null, static fn (Collection $all): Collection => $all->where('id', '<', $reopened))->values()
            ->map(static fn (PerformanceEvent $event): array => [
                'type'   => $event->type->value,
                'label'  => $event->type->label(),
                'by'     => EmployeeStub::from($event->actor?->employee),
                'at'     => $event->created_at->toIso8601String(),
                'reason' => $event->explanation(),
            ])->all();
    }
}
