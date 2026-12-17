<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceScore;
use App\Modules\Performance\Support\EvaluationResult;
use App\Modules\Performance\Support\PartCriteria;
use App\Modules\Performance\Support\ScoreCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of scores (evaluation design §9.1): each act in one
 * transaction, under a lock on the evaluation's row.
 */
class EntryService
{
    /** The criteria the system proposes a score for, by number. */
    private const PROPOSED = [Criterion::Attendance->value => true, Criterion::Tasks->value => true];

    public function __construct(
        private readonly EntryPeople $people,
        private readonly ProposedScores $proposals,
    ) {}

    /**
     * Keep what is entered so far, unchecked. A criterion not named keeps its
     * draft; one named is replaced whole, and emptied it goes.
     *
     * @param  array{scores?: array<int|string, array<string, mixed>>, training_need?: ?string}  $draft  as `PartRequest` validates it
     */
    public function draft(PerformanceEvaluation $evaluation, EvaluationPart $part, User $user, array $draft): void
    {
        DB::transaction(function () use ($evaluation, $part, $user, $draft): void {
            $evaluation = $this->open($evaluation, $part, $user);
            $scores = $draft['scores'] ?? [];
            $this->assertDraftable($evaluation, $part, $scores, isset($draft['training_need']));
            // What they were shown, so submission can tell if it has moved.
            $proposals = array_intersect_key(self::PROPOSED, $scores) === [] ? [] : $this->proposals->for($evaluation, $part);

            foreach ($scores as $criterion => $given) {
                $key = ['criterion' => (int) $criterion, 'part' => $part];
                $entered = [
                    'score'         => isset($given['score']) ? (int) $given['score'] : null,
                    'not_available' => (bool) ($given['not_available'] ?? false),
                    'reason'        => $given['reason'] ?? null,
                ];

                if ($entered === ['score' => null, 'not_available' => false, 'reason' => null]) {
                    $evaluation->scores()->where($key)->delete();
                } else {
                    $evaluation->scores()->updateOrCreate($key, $entered + ['proposed' => ($proposals[(int) $criterion] ?? null)?->score, 'entered_by' => $user->employee->id]);
                }
            }

            if (array_key_exists('training_need', $draft) && $part === EvaluationPart::Manager) {
                $evaluation->update(['training_need' => $draft['training_need']]);
            }
        });
    }

    /**
     * Check the draft against what is proposed now, keep both with the
     * figures behind them, and once every part is in, the result.
     */
    public function submit(PerformanceEvaluation $evaluation, EvaluationPart $part, User $user): PerformanceEvaluation
    {
        return DB::transaction(function () use ($evaluation, $part, $user): PerformanceEvaluation {
            $evaluation = $this->open($evaluation, $part, $user);
            $rows = $this->checked($evaluation, $part);

            foreach ($rows as $criterion => $row) {
                $evaluation->scores()->updateOrCreate(['criterion' => $criterion, 'part' => $part], $row + ['entered_by' => $user->employee->id]);
            }

            $evaluation->fill([
                $part->key().'_submitted_by' => $user->employee->id,
                $part->key().'_submitted_at' => now(),
            ]);
            if (PartCriteria::complete($evaluation)) {
                $evaluation->fill($this->result($evaluation));
            }
            $evaluation->save();

            $evaluation->record(PerformanceEventType::PartSubmitted, $user, [
                'part'   => $part->key(),
                'scores' => array_map(static fn (int $criterion, array $row): array => ['criterion' => $criterion] + $row, array_keys($rows), $rows),
            ] + ($part === EvaluationPart::Manager ? ['training_need' => $evaluation->training_need] : []));

            return $evaluation;
        });
    }

    /**
     * Each criterion of the part as it will be stored; every fault of the
     * draft at once when there is any.
     *
     * @return array<int, array{proposed: ?int, score: ?int, not_available: bool, reason: ?string, figures: ?array<string, mixed>}>
     */
    private function checked(PerformanceEvaluation $evaluation, EvaluationPart $part): array
    {
        $drafts = $evaluation->scores()->where('part', $part)->get()->keyBy(static fn (PerformanceScore $score): int => $score->criterion->value);
        $proposals = $this->proposals->for($evaluation, $part);
        $rows = $errors = [];

        foreach (PartCriteria::for($evaluation, $part) as $criterion) {
            $draft = $drafts[$criterion->value] ?? null;
            $proposal = $proposals[$criterion->value] ?? null;

            // Too few tasks: «غير متاح» by itself, whatever was drafted (plan G9).
            if ($proposal?->applicable === false) {
                $rows[$criterion->value] = ['proposed' => null, 'score' => null, 'not_available' => true, 'reason' => null, 'figures' => $proposal->figures];

                continue;
            }

            $violation = ScoreCheck::violation($criterion, $draft, $proposal);
            if ($violation !== null) {
                $errors["scores.{$criterion->value}"] = $violation;

                continue;
            }

            $rows[$criterion->value] = [
                'proposed'      => $proposal?->score,
                'score'         => $draft->score,
                'not_available' => $draft->not_available,
                'reason'        => $draft->reason,
                'figures'       => $proposal?->figures,
            ];
        }

        return $errors === [] ? $rows : throw ValidationException::withMessages($errors);
    }

    /**
     * Under the least weight that must be scored there is no result, and
     * verification will end it as not issued (evaluation design §9.2).
     *
     * @return array{weights_scored: int, result: ?float, band: ?Band}
     */
    private function result(PerformanceEvaluation $evaluation): array
    {
        $result = EvaluationResult::of($evaluation->templateVersion->weights(), $evaluation->scores()->get());
        $issued = $result->result !== null && $result->weightsScored >= $evaluation->cycle->ruleVersion->rules()->minWeightShare;

        return [
            'weights_scored' => $result->weightsScored,
            'result'         => $issued ? $result->result : null,
            'band'           => $issued ? Band::of($result->result) : null,
        ];
    }

    /** The evaluation under its lock, once this user may still write this part. */
    private function open(PerformanceEvaluation $evaluation, EvaluationPart $part, User $user): PerformanceEvaluation
    {
        $evaluation = PerformanceEvaluation::query()->lockForUpdate()->findOrFail($evaluation->getKey());

        if (! $this->people->mayEnter($evaluation, $part, $user)) {
            throw PerformanceException::forbidden(EntryPeople::CANNOT_OPEN);
        }
        if ($evaluation->status !== EvaluationStatus::Entry) {
            throw new PerformanceException('هذا التقييم ليس في مرحلة الإدخال.');
        }
        if ($evaluation->isSubmitted($part)) {
            throw new PerformanceException('رُفع هذا الجزء، فلا يُعدَّل.');
        }

        return $evaluation;
    }

    /** @param  array<int|string, array<string, mixed>>  $scores */
    private function assertDraftable(PerformanceEvaluation $evaluation, EvaluationPart $part, array $scores, bool $trainingNeed): void
    {
        $criteria = array_map(static fn (Criterion $criterion): int => $criterion->value, PartCriteria::for($evaluation, $part));
        $errors = [];

        foreach ($scores as $criterion => $given) {
            if (! in_array($criterion, $criteria, true)) {
                $errors["scores.{$criterion}"] = 'هذا المعيار ليس في هذا الجزء.';
            } elseif (isset($given['score']) && ($given['not_available'] ?? false)) {
                $errors["scores.{$criterion}"] = 'اختر درجة أو «غير متاح»، لا الاثنين.';
            }
        }
        if ($trainingNeed && $part === EvaluationPart::Hr) {
            $errors['training_need'] = 'الاحتياج التدريبي يكتبه المدير في جزئه.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
