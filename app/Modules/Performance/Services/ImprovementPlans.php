<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\PlanStatus;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\Leaver;
use App\Modules\Performance\Support\Quarter;
use App\Modules\Tasks\Enums\TaskOutcome;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Services\TaskCreation;
use App\Modules\Tasks\Services\TaskPeople;
use App\Modules\Tasks\Services\TaskQueries;
use App\Shared\Services\AccessScope;
use App\Shared\Support\SearchTerm;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * The plan a result under 50 opens (evaluation design §11.4), and the
 * ordinary tasks its employee's managers put in it. Never shown to the
 * employee as a plan: they have its tasks.
 */
class ImprovementPlans
{
    /** The fewest days a plan is given. */
    private const MIN_DAYS = 30;

    public function __construct(
        private readonly AttendanceCalendar $calendar,
        private readonly ManagersToday $today,
        private readonly EvaluationSteps $steps,
        private readonly UnitManagers $managers,
        private readonly AccessScope $scopes,
        private readonly TaskPeople $taskPeople,
        private readonly TaskCreation $creation,
        private readonly TaskQueries $tasks,
    ) {}

    /**
     * Make the plan agree with the result that stands now, null once
     * withdrawn (plan H13). Call it inside the act's transaction.
     *
     * @return ?ImprovementPlan the plan, when this opened it
     */
    public function follow(PerformanceEvaluation $evaluation, ?float $result): ?ImprovementPlan
    {
        $plan = ImprovementPlan::query()->where('evaluation_id', $evaluation->id)->lockForUpdate()->first();

        if ($result === null || Band::of($result) !== Band::Improvement) {
            if ($plan?->status === PlanStatus::Open) {
                $plan->update(['status' => PlanStatus::Cancelled]);
            }

            return null;
        }

        $today = $this->calendar->today();
        if (($plan !== null && $plan->status !== PlanStatus::Cancelled) || Leaver::is($evaluation->employee, $today)) {
            return null;
        }

        $plan ??= new ImprovementPlan(['evaluation_id' => $evaluation->id, 'employee_id' => $evaluation->employee_id]);
        $plan->fill(['opened_on' => $today, 'ends_on' => self::endsOn($evaluation->cycle->period(), $today), 'status' => PlanStatus::Open])->save();

        return $plan;
    }

    /** The first end of a quarter after the one evaluated that leaves the days a plan needs. */
    public static function endsOn(Quarter $evaluated, string $today): string
    {
        $earliest = CarbonImmutable::parse($today)->addDays(self::MIN_DAYS)->toDateString();
        $quarter = $evaluated->next();
        while ($quarter->endsOn() < $earliest) {
            $quarter = $quarter->next();
        }

        return $quarter->endsOn();
    }

    /** @return int how many ended: open, and past their last day */
    public function endThose(string $today): int
    {
        return ImprovementPlan::query()->where('status', PlanStatus::Open)->whereDate('ends_on', '<', $today)->orderBy('id')->get()
            ->each(static fn (ImprovementPlan $plan) => $plan->update(['status' => PlanStatus::Ended]))->count();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function page(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = match ($filters['state'] ?? null) {
            'open'  => $this->readable($user)->where('status', PlanStatus::Open),
            'empty' => $this->empty($this->readable($user)),
            'ended' => $this->readable($user)->where('status', PlanStatus::Ended),
            default => $this->readable($user),
        };

        return $query
            ->when(trim((string) ($filters['search'] ?? '')), static fn (Builder $q, string $term) => $q
                ->whereHas('employee', static fn (Builder $employee) => $employee->where(static function (Builder $any) use ($term): void {
                    foreach (['first_name', 'middle_name', 'last_name', 'employee_number'] as $column) {
                        SearchTerm::orWhere($any, $column, $term);
                    }
                })))
            ->with(['employee.department', 'evaluation.cycle'])->withCount('tasks')
            ->orderBy('status')->orderBy('ends_on')->orderBy('id')->paginate($perPage)
            ->through(fn (ImprovementPlan $plan): array => $this->row($plan));
    }

    /** @return array<string, mixed> the plan with its tasks, each with its result so far */
    public function show(ImprovementPlan $plan, User $user): array
    {
        $this->assertReadable($plan, $user);
        $plan->loadMissing(['employee.department', 'evaluation.cycle'])->loadCount('tasks');
        $today = $this->calendar->today();
        $tasks = $this->tasks->decorate($plan->tasks()->get());
        // HR's manager reads the plan, and not the tasks of a unit they are not over.
        $openable = array_fill_keys($this->taskPeople->visibleTo($user)->whereKey($tasks->modelKeys())->pluck('id')->all(), true);

        return $this->row($plan) + [
            'tasks' => $tasks->map(static fn (Task $task): array => [
                'id'           => $task->id,
                'title'        => $task->title,
                'due_date'     => $task->due_date->toDateString(),
                'status'       => $task->status->value,
                'status_label' => $task->status->label(),
                'outcome'      => TaskOutcome::of($task, $task->effectiveDue->date, $today)->value,
                'can_open'     => isset($openable[$task->id]),
            ])->values()->all(),
            'can_add_task' => $plan->status === PlanStatus::Open && $user->employee !== null && $this->taskPeople->canAssign($user->employee, $plan->employee),
        ];
    }

    /**
     * An ordinary task for the plan's employee, by any manager who may give
     * them one, due before the plan ends.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, UploadedFile>  $files
     */
    public function addTask(ImprovementPlan $plan, User $by, array $input, array $files = []): Task
    {
        $this->assertReadable($plan, $by);

        if ($plan->status !== PlanStatus::Open) {
            throw new PerformanceException('هذه الخطة ليست مفتوحة.');
        }
        if ($input['due_date'] > $plan->ends_on->toDateString()) {
            throw ValidationException::withMessages(['due_date' => "الموعد يجب أن يكون ضمن مدة الخطة (حتى {$plan->ends_on->toDateString()})."]);
        }

        return $this->creation->create($by, ['assignee_id' => $plan->employee_id] + $input, $files, $plan->id);
    }

    /**
     * Open, with nothing in them yet, and someone still here to give it to.
     *
     * @param  Builder<ImprovementPlan>  $query
     * @return Builder<ImprovementPlan>
     */
    public function empty(Builder $query): Builder
    {
        $today = $this->calendar->today();

        return $query->where('status', PlanStatus::Open)->whereDoesntHave('tasks')
            ->whereHas('employee', static fn (Builder $employee) => Leaver::exclude($employee, $today));
    }

    /** How many `page()` lists as empty. */
    public function emptyCount(User $user): int
    {
        return $this->empty($this->readable($user))->count();
    }

    /** @return Builder<ImprovementPlan> those of the people under the unit this user manages today */
    private function underMe(User $user): Builder
    {
        return $this->others($user)->whereHas('employee', fn (Builder $employee) => $this->today->under($employee, $user->employee));
    }

    /** @return Builder<ImprovementPlan> */
    private function readable(User $user): Builder
    {
        $me = $user->employee?->id;
        $scope = $this->scopes->for($user, EvaluationReaders::PERMISSION);

        if ($scope->isUnrestricted() || ($me !== null && in_array($me, [$this->managers->generalManager()?->id, $this->steps->hrManagerId()], true))) {
            return $this->others($user);
        }

        return $this->others($user)->where(fn (Builder $either) => $either
            ->whereIn('id', $this->underMe($user)->select('id'))
            ->orWhereHas('evaluation', static fn (Builder $evaluation) => $evaluation->whereIn('department_id', $scope->departmentIds())));
    }

    private function assertReadable(ImprovementPlan $plan, User $user): void
    {
        if (! $this->readable($user)->whereKey($plan->getKey())->exists()) {
            throw PerformanceException::forbidden('لا يمكنك فتح هذه الخطة.');
        }
    }

    /** @return Builder<ImprovementPlan> never their own */
    private function others(User $user): Builder
    {
        return ImprovementPlan::query()->where('employee_id', '!=', $user->employee?->id ?? 0);
    }

    /** @return array<string, mixed> */
    private function row(ImprovementPlan $plan): array
    {
        $unit = $plan->employee?->department;

        return [
            'id'          => $plan->id,
            'employee'    => EmployeeStub::from($plan->employee),
            'unit'        => $unit === null ? null : ['id' => $unit->id, 'name' => $unit->name],
            'cycle'       => ['id' => $plan->evaluation->cycle->id, 'label' => $plan->evaluation->cycle->period()->label()],
            'opened_on'   => $plan->opened_on->toDateString(),
            'ends_on'     => $plan->ends_on->toDateString(),
            'status'      => ['value' => $plan->status->value, 'label' => $plan->status->label()],
            'tasks_count' => (int) $plan->getAttribute('tasks_count'),
        ];
    }
}
