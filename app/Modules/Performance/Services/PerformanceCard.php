<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\EvaluationPart;

/** What the evaluation asks of this user, for their home page: each number is its own list's. */
class PerformanceCard
{
    public function __construct(
        private readonly EntryPeople $entry,
        private readonly EvaluationSteps $steps,
        private readonly Batches $batches,
        private readonly ImprovementPlans $plans,
        private readonly MyEvaluations $mine,
    ) {}

    /** @return array{to_enter: int, manager_to_enter: int, awaiting_me: int, batches: int, empty_plans: int, unacknowledged: int} */
    public function for(User $user): array
    {
        // The app shows these alone: HR's grid is the dashboard's.
        $managers = $this->toEnter($user, EvaluationPart::Manager);

        return [
            'to_enter'         => $managers + $this->toEnter($user, EvaluationPart::Hr),
            'manager_to_enter' => $managers,
            'awaiting_me'      => count($this->steps->awaiting($user)),
            'batches'          => $this->batches->isMine($user) ? count(array_filter(array_column($this->batches->all($user), 'ready'))) : 0,
            'empty_plans'      => $this->plans->emptyCount($user),
            'unacknowledged'   => $this->mine->unacknowledged($user),
        ];
    }

    private function toEnter(User $user, EvaluationPart $part): int
    {
        return $this->entry->enterable($user, $part)->whereNull($part->key().'_submitted_at')->count();
    }
}
