<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Departments\Models\Department;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceCycle;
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
        $names = Department::withTrashed()->whereKey($rows->pluck('division_id')->filter()->unique())->pluck('name', 'id');

        return $this->counts($rows) + [
            'divisions' => $rows->groupBy(static fn (object $row): int => (int) $row->division_id)
                // Those with no unit (0) come last.
                ->sortBy(static fn (Collection $group, int $id): int => $id ?: PHP_INT_MAX)
                ->map(fn (Collection $group, int $id): array => [
                    'id'     => $id ?: null,
                    'name'   => $names[$id] ?? null,
                    'due_on' => $this->deadlines->dueOn($cycle, $id ?: null),
                    ...$this->counts($group),
                ])->values()->all(),
        ];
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
