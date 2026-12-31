<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Contracts;

/**
 * What an approvable subject implements when its decision belongs to the
 * approver it was sent to and to nobody else: no step of it is reassigned, and
 * a refusal must say why (end-of-service design §4.2, §4.3).
 */
interface DecidedInPerson extends RefusedWithReason
{
    /** Why a step cannot be given to someone else, in Arabic. */
    public static function reassignmentRefusal(): string;
}
