<?php

declare(strict_types=1);

namespace Tests\Feature\Approvals\Fakes;

use App\Modules\Approvals\Contracts\LimitsReassignment;
use App\Modules\Approvals\Contracts\RefusedWithReason;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\HR\Models\Employee;

/** A subject refused only with a reason, whose first step goes only to one person. */
class GuardedApprovable extends FakeApprovable implements LimitsReassignment, RefusedWithReason
{
    public static ?int $only = null;

    public function refusalToReassign(ApprovalStep $step, Employee $to): ?string
    {
        return $step->step_order !== 1 || $to->id === self::$only ? null : 'هذه الخطوة لشخص بعينه.';
    }
}
