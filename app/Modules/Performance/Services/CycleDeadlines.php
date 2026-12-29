<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceCycleExtension;
use App\Modules\Performance\Models\PerformanceEvaluation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** When entry is due, and giving it more time (evaluation design §9.5; plan F11). */
class CycleDeadlines
{
    /** The latest of the cycle's deadline and every extension for the division or for all; null asks about all. */
    public function dueOn(PerformanceCycle $cycle, ?int $divisionId): string
    {
        return $cycle->extensions
            ->filter(static fn (PerformanceCycleExtension $extension): bool => $extension->division_id === null || $extension->division_id === $divisionId)
            ->map(static fn (PerformanceCycleExtension $extension): string => $extension->due_on->toDateString())
            ->push((string) $cycle->entry_due_on?->toDateString())
            ->max();
    }

    /** One evaluation's: its division's, or its own days since it was returned when those are later (plan H4). */
    public function of(PerformanceEvaluation $evaluation): string
    {
        return max(
            $this->dueOn($evaluation->cycle, $evaluation->division_id === null ? null : (int) $evaluation->division_id),
            (string) $evaluation->entry_due_on?->toDateString(),
        );
    }

    public function extend(PerformanceCycle $cycle, ?int $divisionId, string $dueOn, string $reason, User $by): PerformanceCycleExtension
    {
        return DB::transaction(function () use ($cycle, $divisionId, $dueOn, $reason, $by): PerformanceCycleExtension {
            $cycle = PerformanceCycle::query()->lockForUpdate()->findOrFail($cycle->getKey());

            if ($cycle->status !== CycleStatus::Entry) {
                throw new PerformanceException('هذه الدورة ليست في مرحلة الإدخال.');
            }
            if ($divisionId !== null && ! $cycle->evaluations()->where('division_id', $divisionId)->exists()) {
                throw ValidationException::withMessages(['department_id' => 'لا تقييمات لهذه الإدارة في الدورة.']);
            }
            if ($dueOn <= $this->dueOn($cycle, $divisionId)) {
                throw ValidationException::withMessages(['due_on' => 'التاريخ الجديد يجب أن يكون بعد المهلة الحالية.']);
            }

            return PerformanceCycleExtension::create([
                'cycle_id' => $cycle->id, 'division_id' => $divisionId, 'due_on' => $dueOn, 'reason' => $reason, 'created_by' => $by->id,
            ]);
        });
    }
}
