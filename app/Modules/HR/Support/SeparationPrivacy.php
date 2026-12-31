<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Shared\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the server leaves out for the person a leaving is about (end-of-service
 * design §8, §9): telling them is a person's job. Not a policy, because
 * `Gate::before` lets an administrator past every one, and the administrator is
 * somebody's employee too.
 */
final class SeparationPrivacy
{
    /**
     * The audit log, without the rows of this person's leavings, of their
     * approvals and of the approvals' steps.
     *
     * @param  Builder<AuditLog>  $logs
     * @return Builder<AuditLog>
     */
    public static function trail(Builder $logs, ?int $employeeId): Builder
    {
        $records = $employeeId === null ? [] : DB::table('employee_separations')->where('employee_id', $employeeId)->pluck('id')->all();
        if ($records === []) {
            return $logs;
        }

        $record = (new EmployeeSeparation)->getMorphClass();
        $approvals = DB::table('approvals')->where('approvable_type', $record)->whereIn('approvable_id', $records)->pluck('id')->all();
        $steps = DB::table('approval_steps')->whereIn('approval_id', $approvals)->pluck('id')->all();

        foreach ([$record => $records, (new Approval)->getMorphClass() => $approvals, (new ApprovalStep)->getMorphClass() => $steps] as $type => $ids) {
            // A row about nothing (a sign-in) has no type, and NOT (null) is not true in SQL.
            $logs->where(static fn (Builder $row) => $row->whereNull('auditable_type')->orWhere('auditable_type', '!=', $type)->orWhereNotIn('auditable_id', $ids));
        }

        return $logs;
    }

    /** Whether an audit row is about the approval of an end of service, or a step of it: anyone's. */
    public static function isApprovalRow(AuditLog $log): bool
    {
        $approval = match ($log->auditable_type) {
            (new Approval)->getMorphClass()     => (int) $log->auditable_id,
            (new ApprovalStep)->getMorphClass() => DB::table('approval_steps')->where('id', $log->auditable_id)->value('approval_id'),
            default                             => null,
        };

        return $approval !== null
            && DB::table('approvals')->where('id', $approval)->where('approvable_type', (new EmployeeSeparation)->getMorphClass())->exists();
    }

    public static function isAbout(Approval $approval, ?int $employeeId): bool
    {
        return $employeeId !== null
            && $approval->approvable_type === (new EmployeeSeparation)->getMorphClass()
            && EmployeeSeparation::query()->whereKey($approval->approvable_id)->where('employee_id', $employeeId)->exists();
    }

    /** This employee as the reader may see them: in their own eyes, with no last day. */
    public static function seenBy(?User $reader, Employee $employee): Employee
    {
        if ($employee->termination_date === null || $reader?->employee_id === null || (int) $reader->employee_id !== (int) $employee->getKey()) {
            return $employee;
        }

        return (clone $employee)->setAttribute('termination_date', null);
    }
}
