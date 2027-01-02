<?php

declare(strict_types=1);

namespace App\Modules\Custody\Support;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyIncident;
use App\Shared\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the server leaves out for the person a deduction is about (custody
 * design §9): they are told once it is approved, and not before. Not a policy,
 * because `Gate::before` lets an administrator past every one, and the
 * administrator is somebody's employee too.
 */
final class CustodyPrivacy
{
    /** Never approved: waiting, refused, or cancelled before it was decided. */
    public static function isUntold(CustodyDeduction $deduction): bool
    {
        return $deduction->approved_at === null;
    }

    /**
     * The audit log, without the rows of this person's losses, of the
     * deductions they were not told of or that were cancelled since (the row
     * says why, which is Finance's), and of any deduction's approval; nor the
     * requests that were made about them.
     *
     * @param  Builder<AuditLog>  $logs
     * @return Builder<AuditLog>
     */
    public static function trail(Builder $logs, ?int $employeeId): Builder
    {
        $incidents = $employeeId === null ? [] : DB::table('custody_incidents')
            ->join('custody_handovers', 'custody_handovers.id', '=', 'custody_incidents.handover_id')
            ->where('custody_handovers.employee_id', $employeeId)->pluck('custody_incidents.id')->all();
        if ($incidents === []) {
            return $logs;
        }

        $deductions = DB::table('custody_deductions')->whereIn('incident_id', $incidents)->get(['id', 'status', 'approved_at']);
        $approvals = DB::table('approvals')->where('approvable_type', (new CustodyDeduction)->getMorphClass())->whereIn('approvable_id', $deductions->pluck('id'))->pluck('id')->all();

        $withheld = $deductions->filter(static fn (object $one): bool => $one->approved_at === null || (int) $one->status === DeductionStatus::Cancelled->value)->pluck('id')->all();

        return $logs->exceptAbout([
            (new CustodyIncident)->getMorphClass()  => $incidents,
            (new CustodyDeduction)->getMorphClass() => $withheld,
            (new Approval)->getMorphClass()         => $approvals,
            (new ApprovalStep)->getMorphClass()     => DB::table('approval_steps')->whereIn('approval_id', $approvals)->pluck('id')->all(),
        ])->exceptRequestsTo([
            ...array_map(static fn (int $id): string => "api/custody/incidents/{$id}", $incidents),
            ...array_map(static fn (int $id): string => "api/custody/deductions/{$id}", $withheld),
            ...array_map(static fn (int $id): string => "api/approvals/{$id}", $approvals),
        ]);
    }

    /** Whether an audit row is about the approval of a deduction, or a step of it: anyone's. */
    public static function isApprovalRow(AuditLog $log): bool
    {
        return Approval::subjectTypeOf($log) === (new CustodyDeduction)->getMorphClass();
    }

    public static function isAbout(Approval $approval, ?int $employeeId): bool
    {
        return $employeeId !== null
            && $approval->approvable_type === (new CustodyDeduction)->getMorphClass()
            && CustodyDeduction::query()->whereKey($approval->approvable_id)
                ->whereHas('incident.handover', static fn (Builder $handover) => $handover->where('employee_id', $employeeId))->exists();
    }

    public static function hides(User $reader, CustodyDeduction $deduction): bool
    {
        return self::isUntold($deduction) && CustodyReach::isOwn($reader, (int) $deduction->incident->handover->employee_id);
    }

    /** Null in the person's own eyes until it is approved: not even that it is undecided. */
    public static function settlement(CustodyIncident $incident, User $reader): ?string
    {
        $settlement = $incident->settlement();

        return in_array($settlement, ['approved', 'taken'], true) || ! CustodyReach::isOwn($reader, (int) $incident->handover->employee_id)
            ? $settlement
            : null;
    }
}
