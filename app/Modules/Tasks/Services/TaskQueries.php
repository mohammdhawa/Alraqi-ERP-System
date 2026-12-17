<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\ExtensionStatus;
use App\Modules\Tasks\Enums\SubmissionOutcome;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Support\EffectiveDue;
use App\Shared\Support\SearchTerm;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Reading tasks (tasks design §13): the caller's views over what they may see
 * (§4), and the facts every row carries, computed for a page at once.
 */
final class TaskQueries
{
    public const VIEWS = ['mine', 'assigned_by_me', 'collaborating', 'unit', 'to_review'];

    /** `open`: still worked or reviewed. `closed`: done or cancelled. */
    public const STATES = ['open', 'closed'];

    public const ROW_RELATIONS = ['assigner', 'assignee', 'department', 'improvementPlan'];

    public function __construct(
        private readonly TaskPeople $people,
        private readonly TaskCalendar $calendar,
        private readonly AttendanceCalendar $today,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function index(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        $me = $user->employee_id === null ? null : Employee::find($user->employee_id);
        // The review queue is authorised by toReviewIds() itself: a reviewer
        // the review passed to may not otherwise see the task (§4, Q2).
        $query = ($filters['view'] ?? null) === 'to_review' ? Task::query() : $this->people->visibleTo($user);
        $id = (int) ($me?->getKey() ?? 0);

        match ($filters['view'] ?? null) {
            'mine'           => $query->where('assignee_id', $id),
            'assigned_by_me' => $query->where('assigned_by', $id),
            'collaborating'  => $query->whereHas('collaborators', static fn (Builder $c) => $c->where('employee_id', $id)),
            'unit'           => $this->inUnitOf($query, $me),
            'to_review'      => $query->whereKey($me === null ? [] : $this->toReviewIds($me)),
            default          => null,
        };

        $closed = ($filters['state'] ?? null) === 'closed';

        if (isset($filters['state'])) {
            $query->whereIn('status', array_map(
                static fn (TaskStatus $status): int => $status->value,
                array_filter(TaskStatus::cases(), static fn (TaskStatus $status): bool => $status->isOpen() !== $closed),
            ));
        }

        if (($filters['search'] ?? '') !== '') {
            SearchTerm::where($query, 'title', (string) $filters['search']);
        }

        if (isset($filters['status'])) {
            $query->where('status', (int) $filters['status']);
        }

        if (isset($filters['due_from'])) {
            $query->whereDate('due_date', '>=', $filters['due_from']);
        }

        if (isset($filters['due_to'])) {
            $query->whereDate('due_date', '<=', $filters['due_to']);
        }

        if (isset($filters['department_id'])) {
            $query->whereIn('department_id', Department::subtreeIds([(int) $filters['department_id']]));
        }

        if (isset($filters['assignee_id'])) {
            $query->where('assignee_id', (int) $filters['assignee_id']);
        }

        if (isset($filters['series_id'])) {
            $query->where('series_id', (int) $filters['series_id']);
        }

        // What is open reads by what is due first; what is over, by the latest
        // (Q19). Both columns turn together, so the order stays exact.
        $direction = $closed ? 'desc' : 'asc';
        $page = $query->orderBy('due_date', $direction)->orderBy('id', $direction)->paginate($perPage);
        $this->decorate($page->getCollection());

        return $page;
    }

    /**
     * Tasks waiting on this reviewer (plan D8): a submission to decide or an
     * extension to answer. The candidates are the tasks they assigned and those
     * of people in their subtree; the reviewer rule (§4) picks among them.
     *
     * @return array<int, int>
     */
    public function toReviewIds(Employee $reviewer): array
    {
        $unit = $this->people->unitOf($reviewer);
        $subtree = $unit === null ? [] : Department::subtreeIds([(int) $unit->id]);
        $id = (int) $reviewer->getKey();

        $candidates = Task::query()
            ->where(static fn (Builder $q) => $q
                ->where('status', TaskStatus::Submitted->value)
                ->orWhere(static fn (Builder $open) => $open
                    ->whereIn('status', [TaskStatus::New->value, TaskStatus::InProgress->value])
                    ->whereHas('extensions', static fn (Builder $e) => $e->where('status', ExtensionStatus::Pending->value))))
            ->where(static fn (Builder $q) => $q
                ->where('assigned_by', $id)
                ->when($subtree !== [], static fn (Builder $q) => $q->orWhereHas('assignee', static fn (Builder $a) => $a->whereIn('department_id', $subtree))))
            ->get();

        $reviewers = $this->people->reviewersOf($candidates);

        return $candidates
            ->filter(static fn (Task $task): bool => ($reviewers[$task->id] ?? null)?->getKey() === $id)
            ->pluck('id')
            ->map(static fn (mixed $taskId): int => (int) $taskId)
            ->values()
            ->all();
    }

    /**
     * The home screen's card (tasks design §13 end): the person's own new or
     * in-progress tasks due today and past due, by their effective due date,
     * and what waits on their review. Never null; zeros when there is none.
     *
     * @return array{due_today: int, overdue: int, awaiting_my_review: int}
     */
    public function cardFor(Employee $employee): array
    {
        $today = $this->today->today();
        $horizon = CarbonImmutable::parse($today)->addDays(TaskCalendar::MAX_DAYS)->toDateString();

        $open = Task::query()
            ->where('assignee_id', $employee->getKey())
            ->whereIn('status', [TaskStatus::New->value, TaskStatus::InProgress->value])
            ->whereDate('due_date', '<=', $horizon)
            ->get();

        $dues = array_map(static fn (EffectiveDue $due): string => $due->date, $this->calendar->effectiveDues($open));

        return [
            'due_today'          => count(array_filter($dues, static fn (string $date): bool => $date === $today)),
            'overdue'            => count(array_filter($dues, static fn (string $date): bool => $date < $today)),
            'awaiting_my_review' => count($this->toReviewIds($employee)),
        ];
    }

    /**
     * Load what a row shows and compute its effective due date and
     * judgement, for the whole page at once.
     *
     * @param  Collection<int, Task>  $tasks
     * @return Collection<int, Task>
     */
    public function decorate(Collection $tasks): Collection
    {
        if ($tasks->isEmpty()) {
            return $tasks;
        }

        $eloquent = new EloquentCollection($tasks->all());
        $eloquent->loadMissing(self::ROW_RELATIONS);
        // Whom the row hides the plan from.
        $eloquent->whereNotNull('improvement_plan_id')->loadMissing('collaborators');
        $eloquent->loadCount(['submissions as returns_count' => static fn (Builder $q) => $q->where('outcome', SubmissionOutcome::Returned->value)]);
        $eloquent->loadExists(['extensions as has_pending_extension' => static fn (Builder $q) => $q->where('status', ExtensionStatus::Pending->value)]);

        $dues = $this->calendar->effectiveDues($tasks);
        $today = $this->today->today();

        foreach ($tasks as $task) {
            $task->effectiveDue = $dues[$task->id];
            $task->timeliness = $this->calendar->timeliness($task, $dues[$task->id], $today);
        }

        return $tasks;
    }

    /**
     * @param  Builder<Task>  $query
     */
    private function inUnitOf(Builder $query, ?Employee $me): void
    {
        $unit = $me === null ? null : $this->people->unitOf($me);

        $unit === null
            ? $query->whereRaw('1 = 0')
            : $query->whereIn('department_id', Department::subtreeIds([(int) $unit->id]));
    }
}
