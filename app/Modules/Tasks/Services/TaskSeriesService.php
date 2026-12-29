<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Enums\TaskPriority;
use App\Modules\Tasks\Exceptions\TaskException;
use App\Modules\Tasks\Models\TaskSeries;
use App\Modules\Tasks\Requests\TaskAttachmentRules;
use App\Modules\Tasks\Support\SeriesSchedule;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Recurring tasks (tasks design §8, §13; plan E2, E6–E8, Q9, Q10): setting
 * one up, editing what is not generated yet, stopping it, its files, and who
 * sees it. The occurrences themselves are `OccurrenceGenerator`'s.
 */
final class TaskSeriesService
{
    public const VIEWS = ['assigned_by_me', 'unit'];

    public const STATES = ['active', 'stopped', 'ended'];

    public const CANNOT_SEE = 'لا يمكنك الاطلاع على هذا التكرار.';

    public const STOPPED = 'هذا التكرار متوقف.';

    public const ENDS_BEFORE_START = 'تاريخ الانتهاء قبل تاريخ البدء.';

    public const TOO_MANY_FILES = 'لا تزيد المرفقات على 10.';

    public const RELATIONS = ['assigner', 'assignee', 'department', 'stopper.employee', 'attachments'];

    public function __construct(
        private readonly TaskPeople $people,
        private readonly TaskCreation $creation,
        private readonly OccurrenceGenerator $generator,
        private readonly SeriesSchedule $schedule,
        private readonly AttachmentStore $files,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /**
     * A unit's manager sets up a series for someone they may assign. Any
     * occurrence already inside the lead window is made at once (E2).
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, UploadedFile>  $files
     */
    public function create(User $by, array $input, array $files = []): TaskSeries
    {
        $assigner = $by->employee_id === null ? null : Employee::find($by->employee_id);
        $assignee = Employee::find($input['assignee_id']);

        if ($assigner === null || $assignee === null || ! $this->people->canAssign($assigner, $assignee)) {
            throw TaskException::forbidden(TaskCreation::CANNOT_ASSIGN);
        }

        $collaborators = $this->creation->collaborators($input['collaborator_ids'] ?? [], $assigner, $assignee);
        $frequency = TaskFrequency::from((int) $input['frequency']);
        $stored = [];

        try {
            $series = DB::transaction(function () use ($by, $input, $files, $assigner, $assignee, $collaborators, $frequency, &$stored): TaskSeries {
                $series = TaskSeries::create([
                    'title'               => $input['title'],
                    'description'         => $input['description'] ?? null,
                    'priority'            => $input['priority'] ?? TaskPriority::Normal->value,
                    'requires_attachment' => (bool) ($input['requires_attachment'] ?? false),
                    'assigned_by'         => $assigner->getKey(),
                    'assignee_id'         => $assignee->getKey(),
                    'department_id'       => $assignee->department_id,
                    'collaborator_ids'    => $collaborators,
                    'frequency'           => $frequency,
                    'weekday'             => $frequency === TaskFrequency::Weekly ? (int) $input['weekday'] : null,
                    'day_of_month'        => $frequency === TaskFrequency::Monthly ? (int) $input['day_of_month'] : null,
                    'starts_on'           => $input['starts_on'],
                    'ends_on'             => $input['ends_on'] ?? null,
                ]);

                foreach ($files as $file) {
                    $stored[] = $this->files->store($file, $series, $by)->path;
                }

                return $series;
            });
        } catch (Throwable $e) {
            $this->files->deleteFiles($stored);

            throw $e;
        }

        $this->generator->forSeries($series, $this->calendar->today());

        return $series->fresh();
    }

    /**
     * The assigner changes what the occurrences not generated yet will be;
     * those already made are never touched. The assignee and the start never
     * change (Q10, E7). A schedule change that brings a date inside the lead
     * window makes it at once, as on creation (E2).
     *
     * @param  array<string, mixed>  $input
     */
    public function update(TaskSeries $series, User $by, array $input): TaskSeries
    {
        $assigner = $this->assertAssigner($series, $by);

        $changes = array_intersect_key($input, array_flip(['title', 'description', 'priority', 'requires_attachment']));

        if (array_key_exists('collaborator_ids', $input)) {
            $changes['collaborator_ids'] = $this->creation->collaborators($input['collaborator_ids'] ?? [], $assigner, $series->assignee);
        }

        if (array_key_exists('frequency', $input)) {
            $frequency = TaskFrequency::from((int) $input['frequency']);
            $changes['frequency'] = $frequency;
            $changes['weekday'] = $frequency === TaskFrequency::Weekly ? (int) $input['weekday'] : null;
            $changes['day_of_month'] = $frequency === TaskFrequency::Monthly ? (int) $input['day_of_month'] : null;
        }

        if (array_key_exists('ends_on', $input)) {
            if ($input['ends_on'] !== null && $input['ends_on'] < $series->starts_on->toDateString()) {
                throw ValidationException::withMessages(['ends_on' => self::ENDS_BEFORE_START]);
            }

            $changes['ends_on'] = $input['ends_on'];
        }

        DB::transaction(function () use ($series, $changes): void {
            $locked = TaskSeries::query()->lockForUpdate()->findOrFail($series->id);

            if ($locked->isStopped()) {
                throw new TaskException(self::STOPPED);
            }

            $locked->update($changes);
        });

        $this->generator->forSeries($series, $this->calendar->today());

        return $series->fresh();
    }

    /** The assigner or المدير العام; no reason (E8). Its occurrences stay. */
    public function stop(TaskSeries $series, User $by): TaskSeries
    {
        $this->assertVisible($series, $by);
        $me = $this->employeeOf($by);

        if ((int) $series->assigned_by !== (int) $me->getKey() && ! $this->people->isGeneralManager($me)) {
            throw TaskException::forbidden();
        }

        DB::transaction(function () use ($series, $by): void {
            $locked = TaskSeries::query()->lockForUpdate()->findOrFail($series->id);

            if ($locked->isStopped()) {
                throw new TaskException(self::STOPPED);
            }

            $locked->update(['stopped_at' => now(), 'stopped_by' => $by->getKey(), 'stop_reason' => null]);
        });

        return $series->fresh();
    }

    /**
     * Files stored once on the series and shown on every occurrence (Q9): at
     * most 10 in all.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function addFiles(TaskSeries $series, User $by, array $files): TaskSeries
    {
        $this->assertAssigner($series, $by);
        $stored = [];

        try {
            DB::transaction(function () use ($series, $by, $files, &$stored): void {
                $locked = TaskSeries::query()->lockForUpdate()->findOrFail($series->id);

                if ($locked->isStopped()) {
                    throw new TaskException(self::STOPPED);
                }

                if ($locked->attachments()->count() + count($files) > TaskAttachmentRules::MAX_FILES) {
                    throw ValidationException::withMessages(['attachments' => self::TOO_MANY_FILES]);
                }

                foreach ($files as $file) {
                    $stored[] = $this->files->store($file, $locked, $by)->path;
                }
            });
        } catch (Throwable $e) {
            $this->files->deleteFiles($stored);

            throw $e;
        }

        return $series->fresh();
    }

    /**
     * The file leaves the series and every occurrence. The row is soft
     * deleted and the stored file kept, as the record of what was sent.
     */
    public function removeFile(TaskSeries $series, User $by, Attachment $attachment): TaskSeries
    {
        $this->assertAssigner($series, $by);
        abort_unless($this->owns($series, $attachment), 404);

        if ($series->isStopped()) {
            throw new TaskException(self::STOPPED);
        }

        $attachment->delete();

        return $series->fresh();
    }

    public function owns(TaskSeries $series, Attachment $attachment): bool
    {
        return $attachment->attachable_type === 'task_series' && (int) $attachment->attachable_id === (int) $series->id;
    }

    /**
     * The series the caller sees (E6), newest first.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, TaskSeries>
     */
    public function index(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        $me = $user->employee_id === null ? null : Employee::find($user->employee_id);
        $query = $this->visibleTo($me);

        match ($filters['view'] ?? null) {
            'assigned_by_me' => $query->where('assigned_by', (int) $me?->getKey()),
            'unit'           => $query->whereIn('department_id', $this->subtreeOf($me) ?: [0]),
            default          => null,
        };

        if (isset($filters['assignee_id'])) {
            $query->where('assignee_id', (int) $filters['assignee_id']);
        }

        match ($filters['state'] ?? null) {
            'stopped' => $query->whereNotNull('stopped_at'),
            'ended'   => $query->whereKey($this->endedIds()),
            'active'  => $query->whereNull('stopped_at')->whereKeyNot($this->endedIds()),
            default   => null,
        };

        $page = $query->with(self::RELATIONS)->withCount('occurrences')->orderByDesc('id')->paginate($perPage);
        $this->decorate($page->getCollection(), $user);

        return $page;
    }

    /** One series, for the caller, with its read-side facts. */
    public function detail(TaskSeries $series, User $user): TaskSeries
    {
        $series->load(self::RELATIONS)->loadCount('occurrences');
        $this->decorate(new Collection([$series]), $user);

        return $series;
    }

    public function assertVisible(TaskSeries $series, User $user): void
    {
        $me = $user->employee_id === null ? null : Employee::find($user->employee_id);

        if (! $this->visibleTo($me)->whereKey($series->id)->exists()) {
            throw TaskException::forbidden(self::CANNOT_SEE);
        }
    }

    /**
     * The next due date, the collaborators and the caller's abilities, for
     * every series of a page at once.
     *
     * @param  Collection<int, TaskSeries>  $series
     */
    public function decorate(Collection $series, User $user): void
    {
        $me = $user->employee_id === null ? null : (int) $user->employee_id;
        $isGeneralManager = $me !== null && ($employee = Employee::find($me)) !== null && $this->people->isGeneralManager($employee);
        $people = Employee::withTrashed()
            ->whereIn('id', $series->flatMap(static fn (TaskSeries $one): array => $one->collaborator_ids ?? [])->unique()->all())
            ->get()->keyBy('id');

        foreach ($series as $one) {
            $isAssigner = $me !== null && (int) $one->assigned_by === $me;
            $one->nextDue = $this->schedule->nextDue($one);
            $one->collaboratorStubs = collect($one->collaborator_ids ?? [])
                ->map(static fn (int $id): ?array => EmployeeStub::from($people->get($id)))
                ->filter()->values()->all();
            $one->abilities = [
                'can_edit' => $isAssigner && ! $one->isStopped(),
                'can_stop' => ($isAssigner || $isGeneralManager) && ! $one->isStopped(),
            ];
        }
    }

    /** @return Builder<TaskSeries> */
    private function visibleTo(?Employee $me): Builder
    {
        $query = TaskSeries::query();

        if ($me === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->people->isGeneralManager($me)) {
            return $query;
        }

        $subtree = $this->subtreeOf($me);

        return $query->where(static function (Builder $where) use ($me, $subtree): void {
            $where->where('assigned_by', (int) $me->getKey());

            if ($subtree !== []) {
                $where->orWhereIn('department_id', $subtree);
            }
        });
    }

    /** @return array<int, int> */
    private function subtreeOf(?Employee $me): array
    {
        $unit = $me === null ? null : $this->people->unitOf($me);

        return $unit === null ? [] : array_map('intval', Department::subtreeIds([(int) $unit->id]));
    }

    /**
     * The series not stopped whose schedule has no date left: only one with
     * an end can have none.
     *
     * @return array<int, int>
     */
    private function endedIds(): array
    {
        return TaskSeries::query()->whereNull('stopped_at')->whereNotNull('ends_on')->get()
            ->filter(fn (TaskSeries $series): bool => $this->schedule->nextDue($series) === null)
            ->map(static fn (TaskSeries $series): int => (int) $series->id)
            ->values()->all();
    }

    /** The caller's employee, who must be the series' assigner (E6); stopped → 422. */
    private function assertAssigner(TaskSeries $series, User $by): Employee
    {
        $this->assertVisible($series, $by);
        $me = $this->employeeOf($by);

        if ((int) $series->assigned_by !== (int) $me->getKey()) {
            throw TaskException::forbidden();
        }

        if ($series->isStopped()) {
            throw new TaskException(self::STOPPED);
        }

        return $me;
    }

    private function employeeOf(User $user): Employee
    {
        $employee = $user->employee_id === null ? null : Employee::find($user->employee_id);

        if ($employee === null) {
            throw TaskException::forbidden();
        }

        return $employee;
    }
}
