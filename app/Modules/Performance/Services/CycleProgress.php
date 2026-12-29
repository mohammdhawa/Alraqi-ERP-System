<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Departments\Models\Department;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\PartCriteria;
use Illuminate\Support\Collection;

/** How far a cycle has come, by division: counts and deadlines, never a person (evaluation design §7). */
class CycleProgress
{
    public function __construct(private readonly CycleDeadlines $deadlines) {}

    /** @return ?array<string, mixed> null until entry starts */
    public function for(PerformanceCycle $cycle): ?array
    {
        if ($cycle->entry_started_at === null) {
            return null;
        }

        $rows = $cycle->evaluations()->toBase()
            ->selectRaw('division_id, status, COUNT(*) AS total')->groupBy('division_id', 'status')->get();
        $parts = $this->parts($cycle);
        $names = Department::withTrashed()->whereKey($rows->pluck('division_id')->filter()->unique())->pluck('name', 'id');

        return $this->counts($rows) + ['parts' => $this->partCounts($parts)] + [
            'divisions' => $rows->groupBy(static fn (object $row): int => (int) $row->division_id)
                // Those with no unit (0) come last.
                ->sortBy(static fn (Collection $group, int $id): int => $id ?: PHP_INT_MAX)
                ->map(fn (Collection $group, int $id): array => [
                    'id'     => $id ?: null,
                    'name'   => $names[$id] ?? null,
                    'due_on' => $this->deadlines->dueOn($cycle, $id ?: null),
                    ...$this->counts($group),
                    'parts' => $this->partCounts(array_map(static fn (Collection $of): Collection => $of->where('division', $id), $parts)),
                ])->values()->all(),
        ];
    }

    /**
     * Of those in entry: how many are asked for each part, and have it in.
     *
     * @return array<string, Collection<int, \stdClass>> by part, a row a division
     */
    private function parts(PerformanceCycle $cycle): array
    {
        $parts = [];
        foreach (EvaluationPart::cases() as $part) {
            $parts[$part->key()] = PartCriteria::askedOf(PerformanceEvaluation::query(), $part)
                ->where('cycle_id', $cycle->id)->where('status', EvaluationStatus::Entry)->toBase()
                ->selectRaw("COALESCE(division_id, 0) AS division, COUNT(*) AS total, COUNT({$part->key()}_submitted_at) AS submitted")
                ->groupBy('division_id')->get();
        }

        return $parts;
    }

    /**
     * @param  array<string, Collection<int, \stdClass>>  $parts
     * @return array<string, array{submitted: int, total: int}>
     */
    private function partCounts(array $parts): array
    {
        return array_map(static fn (Collection $rows): array => ['submitted' => (int) $rows->sum('submitted'), 'total' => (int) $rows->sum('total')], $parts);
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return array{total: int, by_status: array<int, int>}
     */
    private function counts(Collection $rows): array
    {
        $byStatus = [];
        foreach (EvaluationStatus::cases() as $status) {
            $byStatus[$status->value] = (int) $rows->where('status', $status->value)->sum('total');
        }

        return ['total' => array_sum($byStatus), 'by_status' => $byStatus];
    }
}
