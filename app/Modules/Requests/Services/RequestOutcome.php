<?php

declare(strict_types=1);

namespace App\Modules\Requests\Services;

use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Support\DataChange;
use App\Shared\Support\NotificationEventCatalogue as Events;
use Illuminate\Support\Facades\DB;

/**
 * What a decision does to a request (administrative requests design §4, §11).
 * Runs inside the decision's transaction: if it fails, nothing is decided.
 */
class RequestOutcome
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function decided(AdministrativeRequest $request, Approval $approval): void
    {
        $status = match ($approval->status) {
            ApprovalStatus::Approved  => RequestStatus::Approved,
            ApprovalStatus::Rejected  => RequestStatus::Rejected,
            ApprovalStatus::Cancelled => RequestStatus::Withdrawn,
            ApprovalStatus::Pending   => RequestStatus::Pending,
        };

        $request->update(['status' => $status, 'decided_at' => $approval->decided_at]);
        if ($status === RequestStatus::Approved && $request->changes() !== []) {
            DataChange::apply($request->lockedEmployee(), $request->changes())->save();
        }
        $this->tell($request, $status, $this->lastNote($approval));
    }

    /** The answer, in their words; a request taken back or closed tells nobody. */
    private function tell(AdministrativeRequest $request, RequestStatus $status, ?string $note): void
    {
        [$type, $title, $body] = match ($status) {
            RequestStatus::Approved => [Events::REQUEST_APPROVED, 'تمت الموافقة على طلبك', trim("{$request->type_name}. {$note}")],
            RequestStatus::Rejected => [Events::REQUEST_REJECTED, 'رُفض طلبك', "{$request->type_name}: {$note}"],
            default                 => [null, '', ''],
        };
        $account = $type === null ? null : User::query()->where('employee_id', $request->employee_id)->value('id');

        if ($account !== null) {
            DB::afterCommit(fn () => rescue(fn () => $this->notifications->sendToUser((int) $account, $title, $body, type: $type, reference: $request)));
        }
    }

    /** Of the step that ended it: the last of those decided. */
    private function lastNote(Approval $approval): ?string
    {
        return $approval->steps->filter(static fn (ApprovalStep $step): bool => $step->status->isDecision())->sortBy('step_order')->last()?->note;
    }
}
