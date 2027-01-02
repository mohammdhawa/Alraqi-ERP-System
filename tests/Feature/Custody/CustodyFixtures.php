<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemCondition;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Enums\ItemType;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Custody\Support\SignedText;
use App\Modules\Documents\Enums\Confirmation;
use App\Modules\Documents\Models\EmployeeSignature;
use App\Modules\HR\Models\Employee;
use Illuminate\Support\Facades\DB;
use Tests\Feature\HR\Separations\SeparationFixtures;

/** What the custody tests share. Rows are written as the services leave them. */
trait CustodyFixtures
{
    use SeparationFixtures;

    /** Someone in Finance, acting, with an employee of their own. */
    protected function finance(array $extra = [], ?Employee $employee = null): User
    {
        $employee?->user()->forceDelete();   // one account each: this one takes its place

        return $this->actingAsScopedUser(['custody.manage', ...$extra], ScopeType::Company, null, ($employee ?? $this->colleague())->id);
    }

    /** Someone who reads it, over the company or one unit, acting. */
    protected function viewer(ScopeType $scope = ScopeType::Company, ?int $unitId = null, array $extra = []): User
    {
        return $this->actingAsScopedUser(['custody.view', ...$extra], $scope, $unitId, $this->colleague()->id);
    }

    /** The system administrator, acting, who is somebody's employee too. */
    protected function administrator(): User
    {
        $user = $this->actingAsAdmin();
        $user->update(['employee_id' => $this->colleague()->id]);

        return $user->refresh();
    }

    private function colleague(): Employee
    {
        return Employee::factory()->create(['hire_date' => '2020-01-01']);
    }

    protected function item(array $with = []): CustodyItem
    {
        return CustodyItem::create([
            'type'  => ItemType::Computer,
            'name'  => 'حاسوب '.uniqid(),
            'state' => ItemState::Available,
            ...$with,
        ]);
    }

    /** With this person since yesterday, and not signed for. */
    protected function handed(Employee $to, array $with = [], ?CustodyItem $item = null): CustodyHandover
    {
        $handover = CustodyHandover::create([
            'item_id'     => ($item ?? $this->item())->id,
            'employee_id' => $to->id,
            'handed_on'   => $this->day(-1),
            'condition'   => ItemCondition::Good,
            'status'      => HandoverStatus::Awaiting,
            'asked_at'    => now(),
            ...$with,
        ]);
        $handover->item->update(['state' => match (true) {
            $handover->status->isOpen()              => ItemState::WithEmployee,
            $handover->status === HandoverStatus::Lost => ItemState::Lost,
            default                                  => ItemState::Available,
        }]);

        return $handover->refresh();
    }

    protected function signed(Employee $to, array $with = [], ?CustodyItem $item = null): CustodyHandover
    {
        $signature = EmployeeSignature::query()->where('employee_id', $to->id)->first() ?? $this->drawnSignature($to);
        $handover = $this->handed($to, [
            'status'       => HandoverStatus::Signed,
            'signed_at'    => now(),
            'signature_id' => $signature->id,
            'confirmed_by' => Confirmation::Biometric,
            ...$with,
        ], $item);
        $handover->update(['signed_text' => SignedText::of($handover)]);

        return $handover->refresh();
    }

    protected function drawnSignature(Employee $employee): EmployeeSignature
    {
        return EmployeeSignature::create(['employee_id' => $employee->id, 'path' => 'signatures/'.uniqid().'.enc', 'drawn_on' => 1]);
    }

    protected function incident(CustodyHandover $handover, array $with = []): CustodyIncident
    {
        return CustodyIncident::create([
            'handover_id' => $handover->id,
            'kind'        => IncidentKind::Damaged,
            'happened_on' => $this->day(),
            'details'     => 'سقط من الطاولة',
            'value'       => '100.00',
            ...$with,
        ])->refresh();
    }

    protected function deduction(CustodyIncident $incident, DeductionStatus $status, array $with = []): CustodyDeduction
    {
        return CustodyDeduction::create([
            'incident_id' => $incident->id,
            'amount'      => '50.00',
            'status'      => $status,
            'approved_at' => in_array($status, [DeductionStatus::Approved, DeductionStatus::Taken], true) ? now() : null,
            ...$with,
        ])->refresh();
    }

    /** @return list<array{0: string, 1: ?string}> the type and body of what this account was told of custody, in order */
    protected function custodyTold(User $user): array
    {
        return DB::table('notifications')->where('user_id', $user->id)->where('type', 'like', 'custody%')
            ->orderBy('id')->get()->map(static fn (object $row): array => [$row->type, $row->body])->all();
    }
}
