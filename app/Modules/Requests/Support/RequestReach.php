<?php

declare(strict_types=1);

namespace App\Modules\Requests\Support;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalReassignment;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Shared\Models\Attachment;
use App\Shared\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/** Who reads administrative requests, and what is written about them elsewhere (their design §9). */
final class RequestReach
{
    public const VIEW = 'hr.requests.view';

    /**
     * What an audit row needs beyond its own type's permission: these
     * requests' approvals say why one was refused, and a file's name may say
     * what is in it (plan R8).
     *
     * @return list<string>
     */
    public static function auditPermissions(AuditLog $log): array
    {
        $id = (int) $log->auditable_id;
        $about = match ($log->auditable_type) {
            (new Attachment)->getMorphClass()           => DB::table('attachments')->where('id', $id)->value('attachable_type'),
            (new Approval)->getMorphClass()             => self::subjectOf($id),
            (new ApprovalStep)->getMorphClass()         => self::subjectOf(DB::table('approval_steps')->where('id', $id)->value('approval_id')),
            (new ApprovalReassignment)->getMorphClass() => self::subjectOf(DB::table('approval_reassignments')->where('id', $id)->value('approval_id')),
            default                                     => null,
        };

        return $about === (new AdministrativeRequest)->getMorphClass() ? [self::VIEW] : [];
    }

    private static function subjectOf(int|string|null $approvalId): ?string
    {
        return $approvalId === null ? null : DB::table('approvals')->where('id', $approvalId)->value('approvable_type');
    }
}
