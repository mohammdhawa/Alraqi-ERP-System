<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Support\PermissionHolders;
use App\Shared\Services\ManagementChain;
use App\Shared\Support\NotificationEventCatalogue as Events;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Every notification of the end of service (its design §8). THE PERSON IT IS
 * ABOUT IS TOLD NOTHING, and nobody is told the reason. Each goes after what it
 * tells of is committed, and one that fails undoes nothing.
 */
class SeparationNotifier
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly ManagementChain $chain,
        private readonly UnitManagers $managers,
    ) {}

    /** To whoever recorded it, once المدير العام has decided. */
    public function decided(EmployeeSeparation $record, ?string $refusal = null): void
    {
        $name = $record->employee->full_name;
        $body = $refusal === null
            ? "اعتُمد إنهاء خدمة {$name}. آخر يوم عمل: {$this->lastDay($record)}."
            : "رُفض إنهاء خدمة {$name}: {$refusal}";

        $this->later(fn () => $this->send(array_filter([(int) $record->recorded_by]), Events::SEPARATION_DECIDED, $body, $record));
    }

    /** To the direct manager, unless it was theirs to approve or to record. It opens nothing: they may not read the record. */
    public function approved(EmployeeSeparation $record): void
    {
        $manager = $this->chain->resolve($record->employee);
        $acted = [(int) $record->recorder?->employee_id, ...$this->approvers($record)];

        if ($manager !== null && ! in_array((int) $manager->getKey(), $acted, true)) {
            $this->later(fn () => $this->toEmployee($manager, Events::SEPARATION_APPROVED, $this->person($record)));
        }
    }

    /** Of one already approved: to those its approval was known to, but whoever cancelled it. */
    public function cancelled(EmployeeSeparation $record, ?User $by): void
    {
        $generalManager = $this->managers->generalManager();
        $body = "{$record->employee->full_name} يبقى على رأس عمله.";

        foreach (collect([$generalManager, $this->chain->resolve($record->employee)])->filter()->unique('id') as $employee) {
            if ((int) $employee->getKey() === (int) $by?->employee_id) {
                continue;
            }
            // Only who decided it may open it without managing it.
            $about = in_array((int) $employee->getKey(), $this->approvers($record), true) ? $record : null;
            $this->later(fn () => $this->toEmployee($employee, Events::SEPARATION_CANCELLED, $body, $about));
        }
    }

    public function soon(EmployeeSeparation $record, int $open): void
    {
        $this->toHr($record, "{$this->person($record)} ما زال مفتوحاً: {$open}.");
    }

    public function overdue(EmployeeSeparation $record): void
    {
        $this->toHr($record, "مضى آخر يوم عمل ل{$record->employee->full_name} ({$this->lastDay($record)}) دون قرار، وما زال حسابه يعمل.");
    }

    public function failed(EmployeeSeparation $record): void
    {
        $this->toHr($record, "تعذّر إغلاق خدمة {$record->employee->full_name}. تُعاد المحاولة كل ساعة.");
    }

    /** @param  array{to_settle: int, unit: ?array{name: string, unavailable: bool}}  $handover  what was left, as written on the record */
    public function closed(EmployeeSeparation $record, array $handover): void
    {
        $body = "{$this->person($record)} بقي مفتوحاً: {$handover['to_settle']}.";
        if ($handover['unit']['unavailable'] ?? false) {
            $body .= $record->nextManager === null
                ? ' وحدته بلا مدير.'   // one they came to manage since
                : " وحدته بلا مدير: تعذّر تسليمها إلى {$record->nextManager->full_name}.";
        }

        $this->toHr($record, $body, 'انتهت خدمة موظف');
    }

    public function unitAssigned(Employee $manager, string $unit): void
    {
        $this->later(fn () => $this->toEmployee($manager, Events::UNIT_MANAGER_ASSIGNED, "وحدة {$unit}."));
    }

    /** Everyone who manages it, each for whom they may see; so never the person themself. */
    private function toHr(EmployeeSeparation $record, string $body, ?string $title = null): void
    {
        $this->later(function () use ($record, $body, $title): void {
            $holders = PermissionHolders::of(EmployeeSeparations::PERMISSION)
                ->filter(static fn (User $holder): bool => EmployeeSeparations::manages($holder, $record->employee));

            $this->send($holders->modelKeys(), Events::SEPARATIONS_ATTENTION, $body, $record, $title);
        });
    }

    private function toEmployee(Employee $employee, string $type, string $body, ?EmployeeSeparation $about = null): void
    {
        $this->send(User::query()->where('employee_id', $employee->getKey())->pluck('id')->map(intval(...))->all(), $type, $body, $about);
    }

    /** @param  array<int, int>  $users */
    private function send(array $users, string $type, string $body, ?EmployeeSeparation $about, ?string $title = null): void
    {
        $this->notifications->sendToUsers($users, $title ?? (string) Events::labelOf($type), $body, $type, $about);
    }

    /** @return list<int> the employees its approval was sent to; none when it needed no approval */
    private function approvers(EmployeeSeparation $record): array
    {
        return $record->approval?->steps->pluck('approver_id')->map(intval(...))->all() ?? [];
    }

    private function person(EmployeeSeparation $record): string
    {
        return "{$record->employee->full_name}، آخر يوم عمل: {$this->lastDay($record)}.";
    }

    private function lastDay(EmployeeSeparation $record): string
    {
        return $record->last_day->toDateString();
    }

    private function later(Closure $send): void
    {
        DB::afterCommit(static fn () => rescue($send));
    }
}
