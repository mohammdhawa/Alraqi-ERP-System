<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Support;

use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Departments\Models\Department;
use Illuminate\Database\Eloquent\Builder;

/**
 * «عند مدير الموارد البشرية» (HR's home, its design §7): undecided, and the
 * turn is now of whoever manages the unit coded as HR today. By the person,
 * not by how the step was resolved: one reassigned to somebody else is not
 * with HR.
 */
final class WithHrManager
{
    public static function id(): ?int
    {
        $manager = Department::query()->where('code', (string) config('leave.hr_unit_code', 'HR'))->value('manager_id');

        return $manager === null ? null : (int) $manager;
    }

    /** @param  Builder<Approval>  $approvals */
    public static function apply(Builder $approvals): void
    {
        $manager = self::id();

        if ($manager === null) {
            $approvals->whereRaw('1 = 0');

            return;
        }

        $approvals
            ->where($approvals->qualifyColumn('status'), ApprovalStatus::Pending)
            ->whereIn($approvals->qualifyColumn('id'), ApprovalStep::query()->current()->where('approver_id', $manager)->select('approval_id'));
    }
}
