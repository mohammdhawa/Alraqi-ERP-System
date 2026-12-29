<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Models\ImprovementPlan;
use Carbon\CarbonImmutable;

/**
 * What the mornings after entry say (evaluation design §11.8): one digest to
 * each person something waits on, and the plans still empty, weekly.
 */
class RouteReminders
{
    public function __construct(
        private readonly EvaluationSteps $steps,
        private readonly Batches $batches,
        private readonly ImprovementPlans $plans,
        private readonly ManagersToday $managers,
        private readonly ReminderDays $days,
        private readonly PerformanceNotifier $notifier,
    ) {}

    /** @return array{awaiting: int, empty_plans: int} notifications sent */
    public function run(string $today): array
    {
        return ['awaiting' => $this->digest($today), 'empty_plans' => $this->remindEmptyPlans($today)];
    }

    /** The number is what `awaiting_me` lists, and for المدير العام what the ready batches hold. */
    private function digest(string $today): int
    {
        // Every step is held by a unit's manager.
        $managers = User::query()->where('is_active', true)
            ->whereIn('employee_id', Department::query()->whereNotNull('manager_id')->select('manager_id'))
            ->with('employee')->orderBy('id')->get();
        $waiting = [];

        foreach ($managers as $user) {
            $count = count($this->steps->awaiting($user));
            foreach ($this->batches->isMine($user) ? $this->batches->all($user) : [] as $batch) {
                $count += $batch['ready'] ? $batch['waiting'] : 0;
            }
            if ($count > 0) {
                $waiting[(int) $user->employee_id] = $count;
            }
        }

        $atWork = $this->days->working(array_keys($waiting), $today);
        foreach ($atWork as $employeeId) {
            $this->notifier->awaitingDecision($employeeId, $waiting[$employeeId]);
        }

        return count($atWork);
    }

    /** On each manager's first working day from every seventh day after a plan opened. */
    private function remindEmptyPlans(string $today): int
    {
        $sent = 0;
        $empty = $this->plans->empty(ImprovementPlan::query())->with('employee')->orderBy('id')->get();
        $managers = $empty->isEmpty() ? [] : $this->managers->of($empty->map(static fn (ImprovementPlan $plan): ?Employee => $plan->employee)->filter()->unique('id'));

        foreach ($empty as $plan) {
            $manager = $managers[$plan->employee_id] ?? null;
            $weeks = intdiv((int) CarbonImmutable::parse($plan->opened_on->toDateString())->diffInDays(CarbonImmutable::parse($today)), 7);

            if ($manager !== null && $weeks > 0 && $this->days->isFirstFrom($manager, $plan->opened_on->addDays(7 * $weeks)->toDateString(), $today)) {
                $this->notifier->planOpened($plan, $manager);
                $sent++;
            }
        }

        return $sent;
    }
}
