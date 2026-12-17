<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * المدير العام's approval, an إدارة at a time (evaluation design §9.6). A
 * batch is a query, not a row: its division's evaluations in approval. It is
 * ready when none of the division is before that step, those returned from it
 * or reopened aside: these come later, on their own (plan H8).
 */
class Batches
{
    public const NOT_YOURS = 'هذه الصفحة للمدير العام.';

    public function __construct(
        private readonly EvaluationSteps $steps,
        private readonly EvaluationRoute $route,
        private readonly Publication $publication,
    ) {}

    public function assertMine(User $user): void
    {
        if (! $this->isMine($user)) {
            throw PerformanceException::forbidden(self::NOT_YOURS);
        }
    }

    public function isMine(User $user): bool
    {
        return $user->employee !== null && $user->employee->id === $this->steps->generalManagerId();
    }

    /**
     * Those with anything in approval or before it, the ready first.
     *
     * @return list<array<string, mixed>>
     */
    public function all(User $user, ?int $cycleId = null): array
    {
        $rows = $this->counted($this->theirs($user))
            ->when($cycleId, static fn (Builder $query) => $query->where('cycle_id', $cycleId))
            ->whereNotNull('division_id')->groupBy('cycle_id', 'division_id')->selectRaw('cycle_id, division_id')->toBase()->get();
        $cycles = PerformanceCycle::query()->whereKey($rows->pluck('cycle_id')->unique())->get()->keyBy('id');
        $divisions = Department::withTrashed()->whereKey($rows->pluck('division_id')->unique())->get()->keyBy('id');

        return $rows->filter(static fn (object $row): bool => $row->waiting + $row->pending > 0)
            ->map(fn (object $row): array => $this->summary($cycles[$row->cycle_id], $divisions[$row->division_id], $row))
            ->sortBy([['ready', 'desc'], ['cycle.id', 'desc'], ['division.id', 'asc']])->values()->all();
    }

    /** @return array<string, mixed> one batch with its results, and the stamp its approval must carry */
    public function show(User $user, PerformanceCycle $cycle, Department $division): array
    {
        $counts = $this->counted($this->of($user, $cycle, $division))->toBase()->first();
        $waiting = $this->waiting($user, $cycle, $division)->with(['employee', 'department', 'jobTitle'])->orderBy('department_id')->orderBy('employee_id')->get();
        $period = $cycle->period()->previous();
        $previous = PerformanceEvaluation::query()
            ->whereHas('cycle', static fn (Builder $query) => $query->where('year', $period->year)->where('quarter', $period->number))
            ->where(static fn (Builder $query) => $query->where('division_id', $division->id)->orWhereIn('employee_id', $waiting->pluck('employee_id')))
            ->with('currentVersion')->get();

        return $this->summary($cycle, $division, $counts) + [
            'stamp'          => self::stamp($waiting),
            'bands'          => self::spread($waiting->pluck('band')),
            'previous_bands' => self::spread($previous->where('division_id', $division->id)->map(static fn (PerformanceEvaluation $evaluation): ?Band => $evaluation->standing()?->band)),
            'evaluations'    => $waiting->map(static fn (PerformanceEvaluation $evaluation): array => [
                'id'              => $evaluation->id,
                'employee'        => EmployeeStub::from($evaluation->employee),
                'unit'            => $evaluation->department === null ? null : ['id' => $evaluation->department->id, 'name' => $evaluation->department->name],
                'job_title'       => $evaluation->jobTitle === null ? null : ['id' => $evaluation->jobTitle->id, 'name' => $evaluation->jobTitle->name],
                'result'          => $evaluation->result,
                'band'            => $evaluation->band?->value,
                'will_be_issued'  => $evaluation->result !== null,
                'supplementary'   => $evaluation->supplementary,
                'previous_result' => $previous->firstWhere('employee_id', $evaluation->employee_id)?->standing()?->result,
            ])->all(),
        ];
    }

    /**
     * All of it or none: what has a result is published, and what had too few
     * weights scored is closed as not issued.
     *
     * @return array{published: int, not_issued: int}
     */
    public function approve(User $user, PerformanceCycle $cycle, Department $division, string $stamp): array
    {
        return DB::transaction(function () use ($user, $cycle, $division, $stamp): array {
            $this->assertMine($user);
            $waiting = $this->waiting($user, $cycle, $division)->orderBy('id')->lockForUpdate()->get();
            $pending = (int) $this->counted($this->of($user, $cycle, $division))->toBase()->first()->pending;

            if ($pending > 0) {
                throw new PerformanceException("لم تكتمل هذه الدفعة بعد. بقي {$pending}.");
            }
            if ($waiting->isEmpty()) {
                throw new PerformanceException('لا تقييمات بانتظار اعتمادك في هذه الإدارة.');
            }
            if (! hash_equals(self::stamp($waiting), $stamp)) {
                throw new PerformanceException('تغيّرت الدفعة منذ فتحتها. راجعها ثم اعتمدها.');
            }

            $batch = ['batch' => (string) Str::uuid()];
            $published = 0;

            foreach ($waiting as $evaluation) {
                if ($evaluation->result === null) {
                    $this->route->close($evaluation, $user, $batch);

                    continue;
                }
                $reopened = $evaluation->events()->where('type', PerformanceEventType::Reopened)->exists();
                $version = $this->publication->publish($evaluation, $reopened ? VersionOrigin::Reopening : VersionOrigin::Approval, $user);
                $evaluation->record(PerformanceEventType::Approved, $user, $batch + ['version' => $version->number]);
                $published++;
            }
            $this->route->completeCycle((int) $cycle->id);

            return ['published' => $published, 'not_issued' => $waiting->count() - $published];
        });
    }

    /**
     * A fingerprint of what is waiting and its results: an approval that does
     * not carry the present one approves something unseen (plan H9).
     *
     * @param  Collection<int, PerformanceEvaluation>  $waiting
     */
    private static function stamp(Collection $waiting): string
    {
        return sha1($waiting->sortBy('id')
            ->map(static fn (PerformanceEvaluation $evaluation): string => "{$evaluation->id}:{$evaluation->result}:{$evaluation->status_since->getTimestamp()}")->implode(','));
    }

    /**
     * @param  Collection<int, ?Band>  $bands
     * @return array<int, int> band → how many
     */
    private static function spread(Collection $bands): array
    {
        $spread = [];
        foreach (Band::cases() as $band) {
            $spread[$band->value] = $bands->filter(static fn (?Band $given): bool => $given === $band)->count();
        }

        return $spread;
    }

    /** @return array<string, mixed> */
    private function summary(PerformanceCycle $cycle, Department $division, object $counts): array
    {
        return [
            'cycle'         => ['id' => $cycle->id, 'label' => $cycle->period()->label()],
            'division'      => ['id' => $division->id, 'name' => $division->name],
            'ready'         => $counts->waiting > 0 && (int) $counts->pending === 0,
            'waiting'       => (int) $counts->waiting,
            'pending'       => (int) $counts->pending,
            'supplementary' => (int) $counts->supplementary,
        ];
    }

    /**
     * How many wait, how many are before that, and how many of those waiting
     * come after their division's batch.
     *
     * @param  Builder<PerformanceEvaluation>  $query
     * @return Builder<PerformanceEvaluation>
     */
    private function counted(Builder $query): Builder
    {
        $before = [EvaluationStatus::Entry->value, EvaluationStatus::Review->value, EvaluationStatus::Verification->value];

        return $query
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) AS waiting', [EvaluationStatus::Approval->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status IN (?, ?, ?) AND supplementary = 0 THEN 1 ELSE 0 END), 0) AS pending', $before)
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND supplementary = 1 THEN 1 ELSE 0 END), 0) AS supplementary', [EvaluationStatus::Approval->value]);
    }

    /** @return Builder<PerformanceEvaluation> */
    private function waiting(User $user, PerformanceCycle $cycle, Department $division): Builder
    {
        return $this->of($user, $cycle, $division)->where('status', EvaluationStatus::Approval);
    }

    /** @return Builder<PerformanceEvaluation> */
    private function of(User $user, PerformanceCycle $cycle, Department $division): Builder
    {
        return $this->theirs($user)->where('cycle_id', $cycle->id)->where('division_id', $division->id);
    }

    /** @return Builder<PerformanceEvaluation> never their own, left from before they had the post */
    private function theirs(User $user): Builder
    {
        return PerformanceEvaluation::query()->where('employee_id', '!=', $user->employee?->id ?? 0);
    }
}
