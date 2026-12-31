<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Contracts;

use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\HR\Models\Employee;

/**
 * What an approvable subject implements when a step of it may be handed only
 * to certain people. Asked after the engine's own rules, before anything is
 * written. A subject none of whose steps move is `DecidedInPerson`.
 */
interface LimitsReassignment
{
    /** Null to allow it, or why not, in Arabic. */
    public function refusalToReassign(ApprovalStep $step, Employee $to): ?string;
}
