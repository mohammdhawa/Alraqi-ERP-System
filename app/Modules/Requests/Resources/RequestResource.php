<?php

declare(strict_types=1);

namespace App\Modules\Requests\Resources;

use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Approvals\Resources\ApprovalResource;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Leave\Resources\AttachmentResource;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Support\DataChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One request in full, with `RequestPage::whole()` loaded; `row()` is the
 * page's, which needs the employee, the type and the steps' approvers.
 *
 * @mixin AdministrativeRequest
 */
class RequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public static function row(AdministrativeRequest $request): array
    {
        $current = $request->approval?->currentOrder();

        return [
            ...self::heading($request),
            'summary'      => $request->summary(),
            'waiting_with' => $current === null ? [] : $request->approval->steps
                ->filter(static fn (ApprovalStep $step): bool => $step->isPending() && $step->step_order === $current)
                ->map(static fn (ApprovalStep $step): ?string => $step->approver?->full_name)->filter()->values()->all(),
            ...self::times($request),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $approval = $this->approval === null ? null : (new ApprovalResource($this->approval))->resolve($request);

        return [
            ...self::heading($this->resource),
            'text'        => $this->text,
            'changes'     => self::changes($this->resource),
            'attachments' => AttachmentResource::collection($this->attachments)->resolve($request),
            'approval'    => $approval,
            ...self::times($this->resource),
            // Reading it gives no right to decide it (plan R7).
            'can' => ['decide' => $approval['can_act'] ?? false, 'withdraw' => $approval['can_withdraw'] ?? false],
        ];
    }

    /** @return array<string, mixed> */
    private static function heading(AdministrativeRequest $request): array
    {
        return [
            'id'       => $request->id,
            'type'     => ['id' => (int) $request->type_id, 'key' => $request->type->key?->value, 'name' => $request->type_name],
            'state'    => $request->status->toArray(),
            'employee' => EmployeeStub::from($request->employee),
        ];
    }

    /** @return array<string, string|null> */
    private static function times(AdministrativeRequest $request): array
    {
        return ['sent_at' => $request->created_at?->toIso8601String(), 'decided_at' => $request->decided_at?->toIso8601String()];
    }

    /**
     * What was asked, beside the record as it is while an answer is awaited:
     * HR may have changed it since. Afterwards it says nothing.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function changes(AdministrativeRequest $request): ?array
    {
        if ($request->changes() === []) {
            return null;
        }
        $now = $request->status === RequestStatus::Pending && $request->employee instanceof Employee ? DataChange::current($request->employee) : null;

        return collect(array_intersect_key(DataChange::FIELDS, $request->changes()))->map(static function (string $label, string $field) use ($request, $now): array {
            ['from' => $from, 'to' => $to] = $request->changes()[$field];

            return [
                'field' => $field,
                'label' => $label,
                'from'  => DataChange::shown($field, $from),
                'to'    => DataChange::shown($field, $to),
                'now'   => $now === null ? null : DataChange::shown($field, $now[$field]),
                'moved' => $now === null ? null : $now[$field] !== $from,
            ];
        })->values()->all();
    }
}
