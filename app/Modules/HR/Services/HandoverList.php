<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Enums\StepStatus;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Documents\Models\Document;
use App\Modules\HR\Models\Employee;
use App\Modules\Leave\Enums\LeaveStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Services\LeaveBalances;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Support\PartCriteria;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Scheduling\Enums\ShiftSwapStatus;
use App\Modules\Scheduling\Models\ShiftSwap;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSeries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What someone who leaves still has open (end-of-service design §7), worked
 * out whenever it is read and written on the record at closing. It warns and
 * never stops. Counts, titles and dates alone: whoever reads it may hold no
 * permission of the modules they come from.
 *
 * @phpstan-type Counts array{tasks: int, approvals: int, documents: int, evaluations: int, custody: int, to_settle: int}
 */
class HandoverList
{
    private const TITLES = 50;

    public function __construct(private readonly LeaveBalances $balances) {}

    /**
     * @param  ?string  $lastDay  null while the form has not asked for it
     * @return array{tasks: array{count: int, titles: list<string>}, series: int, approvals: int, documents: int, evaluations: int, own_requests: array{leaves: int, swaps: int, requests: int}, leave_after: list<array{from: string, to: string}>, leave_left: int, custody: array{count: int, items: list<array{name: string, signed: bool}>}, to_settle: int}
     */
    public function for(Employee $employee, ?string $lastDay, string $today): array
    {
        $id = (int) $employee->getKey();
        $counts = $this->countsFor([$id])[$id];

        return [
            'tasks' => [
                'count'  => $counts['tasks'],
                'titles' => $this->tasks([$id])->orderBy('due_date')->orderBy('id')->limit(self::TITLES)->pluck('title')->all(),
            ],
            'series' => TaskSeries::query()->where('assignee_id', $id)->whereNull('stopped_at')
                ->where(static fn (Builder $still) => $still->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))->count(),
            'approvals'    => $counts['approvals'],
            'documents'    => $counts['documents'],
            'evaluations'  => $counts['evaluations'],
            'own_requests' => [
                'leaves'   => LeaveRequest::query()->where('employee_id', $id)->where('status', LeaveStatus::Pending)->count(),
                'swaps'    => ShiftSwap::query()->where('requester_id', $id)->where('status', ShiftSwapStatus::Pending)->count(),
                'requests' => AdministrativeRequest::query()->where('employee_id', $id)->inState(RequestStatus::Pending)->count(),
            ],
            'leave_after' => $lastDay === null ? [] : $this->leaveAfter($id, $lastDay),
            'leave_left'  => $this->balances->remaining($id, Carbon::parse($lastDay ?? $today)->year),
            'custody'     => [
                'count' => $counts['custody'],
                'items' => CustodyHandover::query()->open()->where('employee_id', $id)->with('item')->orderBy('id')->limit(self::TITLES)->get()
                    ->map(static fn (CustodyHandover $one): array => ['name' => $one->item->name, 'signed' => $one->status === HandoverStatus::Signed])->all(),
            ],
            'to_settle' => $counts['to_settle'],
        ];
    }

    /**
     * What somebody has to see to, for a page of people in four queries.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, Counts> with each person asked for
     */
    public function countsFor(array $employeeIds): array
    {
        $tasks = $this->tasks($employeeIds)->groupBy('assignee_id')->selectRaw('assignee_id, count(*) as many')->pluck('many', 'assignee_id');

        // At any order: each has to be reassigned, not only the one whose turn it is.
        $steps = ApprovalStep::query()->whereIn('approver_id', $employeeIds)->where('approval_steps.status', StepStatus::Pending)
            ->join('approvals', static fn ($join) => $join->on('approvals.id', '=', 'approval_steps.approval_id')->whereNull('approvals.deleted_at'))
            ->where('approvals.status', ApprovalStatus::Pending)
            ->groupBy('approver_id', 'approvals.approvable_type')
            ->selectRaw('approver_id, approvals.approvable_type, count(*) as many')
            ->toBase()->get()->groupBy('approver_id');

        $evaluations = PartCriteria::askedOf(PerformanceEvaluation::query(), EvaluationPart::Manager)
            ->whereIn('evaluator_id', $employeeIds)->where('status', EvaluationStatus::Entry)->whereNull('manager_submitted_at')
            ->groupBy('evaluator_id')->selectRaw('evaluator_id, count(*) as many')->pluck('many', 'evaluator_id');

        $custody = CustodyHandover::query()->open()->whereIn('employee_id', $employeeIds)
            ->groupBy('employee_id')->selectRaw('employee_id, count(*) as many')->pluck('many', 'employee_id');

        $document = (new Document)->getMorphClass();
        $counts = [];
        foreach ($employeeIds as $id) {
            $theirs = $steps[$id] ?? collect();
            $one = [
                'tasks'       => (int) ($tasks[$id] ?? 0),
                'approvals'   => (int) $theirs->where('approvable_type', '!=', $document)->sum('many'),
                'documents'   => (int) $theirs->where('approvable_type', $document)->sum('many'),
                'evaluations' => (int) ($evaluations[$id] ?? 0),
                'custody'     => (int) ($custody[$id] ?? 0),
            ];
            $counts[$id] = [...$one, 'to_settle' => array_sum($one)];
        }

        return $counts;
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Builder<Task>
     */
    private function tasks(array $employeeIds): Builder
    {
        return Task::query()->whereIn('assignee_id', $employeeIds)
            ->whereIn('status', array_filter(TaskStatus::cases(), static fn (TaskStatus $status): bool => $status->isOpen()));
    }

    /** @return list<array{from: string, to: string}> the days of approved leave that come after it */
    private function leaveAfter(int $employeeId, string $lastDay): array
    {
        $next = Carbon::parse($lastDay)->addDay()->toDateString();

        return LeaveRequest::query()->approved()->where('employee_id', $employeeId)
            ->whereDate('end_date', '>', $lastDay)->orderBy('start_date')->orderBy('id')->get()
            ->map(static fn (LeaveRequest $leave): array => [
                'from' => max($next, $leave->start_date->toDateString()),
                'to'   => $leave->end_date->toDateString(),
            ])->values()->all();
    }
}
