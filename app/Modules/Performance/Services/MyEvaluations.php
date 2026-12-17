<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The employee's own evaluations (evaluation design §11.2): the approved
 * result and its band, and nothing of how it was reached or where it stands.
 */
class MyEvaluations
{
    public const NOT_ISSUED = 'لم يصدر تقييم عن هذا الربع.';

    public function __construct(private readonly ReviewRequests $reviews) {}

    /** @return list<array<string, mixed>> newest quarter first */
    public function all(User $user): array
    {
        return $this->mine($user)->with(['cycle.ruleVersion', 'currentVersion', 'reviewRequest'])->get()
            ->sortByDesc(static fn (PerformanceEvaluation $evaluation): string => $evaluation->cycle->starts_on->toDateString())
            ->map(fn (PerformanceEvaluation $evaluation): array => $this->row($evaluation))->values()->all();
    }

    /** @return array<string, mixed> another's, or one not out yet, is not found */
    public function one(User $user, int $id): array
    {
        return $this->row($this->mine($user)->findOrFail($id));
    }

    /**
     * «اطّلعت»: a date on the version read, and nothing else (plan H11).
     *
     * @return array<string, mixed>
     */
    public function acknowledge(User $user, int $id): array
    {
        return DB::transaction(function () use ($user, $id): array {
            $evaluation = $this->mine($user)->lockForUpdate()->findOrFail($id);
            $version = $evaluation->standing() ?? throw new PerformanceException(self::NOT_ISSUED);

            if ($version->acknowledged_at === null) {
                $version->update(['acknowledged_at' => now()]);
                $evaluation->record(PerformanceEventType::Acknowledged, $user, ['version' => $version->number]);
            }

            return $this->row($evaluation);
        });
    }

    /** @return array<string, mixed> */
    public function askReview(User $user, int $id, string $reason): array
    {
        return $this->row($this->reviews->ask($this->mine($user)->findOrFail($id), $user, $reason));
    }

    public function unacknowledged(User $user): int
    {
        return $this->mine($user)->withStanding()
            ->whereHas('currentVersion', static fn (Builder $version) => $version->whereNull('acknowledged_at'))->count();
    }

    /** @return Builder<PerformanceEvaluation> with a result out, or closed without one */
    private function mine(User $user): Builder
    {
        return PerformanceEvaluation::query()->where('employee_id', $user->employee?->id ?? 0)
            ->concluded();
    }

    /** @return array<string, mixed> */
    private function row(PerformanceEvaluation $evaluation): array
    {
        $version = $evaluation->standing();

        return [
            'id'              => $evaluation->id,
            'cycle'           => ['id' => $evaluation->cycle->id, 'label' => $evaluation->cycle->period()->label()],
            'issued'          => $version !== null,
            'message'         => $version === null ? self::NOT_ISSUED : null,
            'result'          => $version?->result,
            'band'            => $version?->band->value,
            'band_label'      => $version?->band->label(),
            'published_at'    => $version?->approved_at->toIso8601String(),
            'acknowledged_at' => $version?->acknowledged_at?->toIso8601String(),
            'review'          => $this->reviews->forEmployee($evaluation),
        ];
    }
}
