<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Support\CustodyReach;
use Illuminate\Support\Facades\DB;

/** What was lost or damaged, and «بلا حسم» (custody design §7). What is taken for it is `CustodyDeductions`. */
class CustodyIncidents
{
    public const SETTLED = 'لهذا الفقدان أو التلف حسم قائم.';

    public function __construct(
        private readonly CustodyHandovers $handovers,
        private readonly CustodyNotifier $notifier,
    ) {}

    /**
     * A loss ends the handover; damage does not, and may be noticed once the
     * item is back.
     *
     * @param  array<string, mixed>  $fields  validated: kind, happened_on, details, value
     */
    public function record(CustodyHandover $handover, array $fields, User $by): CustodyIncident
    {
        CustodyReach::refuseOwn($by, (int) $handover->employee_id);

        return DB::transaction(function () use ($handover, $fields, $by): CustodyIncident {
            [$item, $locked] = $this->handovers->locked($handover);
            $isLoss = IncidentKind::from((int) $fields['kind']) === IncidentKind::Lost;
            if (! $locked->status->isOpen() && ($isLoss || $locked->status !== HandoverStatus::Returned)) {
                throw CustodyException::conflict(CustodyHandovers::OVER);
            }
            CustodyHandovers::refuseBefore($locked, $fields['happened_on'], 'happened_on');

            $incident = $locked->incidents()->create([...$fields, 'recorded_by' => $by->getKey()]);
            if ($isLoss) {
                $locked->update(['status' => HandoverStatus::Lost]);
                $item->update(['state' => ItemState::Lost]);
            }
            $this->notifier->reported($incident->setRelation('handover', $locked));

            return $incident;
        });
    }

    /**
     * Until money hangs on it; the audit log keeps what it said before.
     *
     * @param  array<string, mixed>  $changes  validated, only what was sent: happened_on, details, value
     */
    public function correct(CustodyIncident $incident, array $changes, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $incident->handover->employee_id);

        DB::transaction(function () use ($incident, $changes, $by): void {
            $locked = $this->locked($incident);
            if ($locked->liveDeduction()->exists()) {
                throw CustodyException::conflict('لهذا الفقدان أو التلف حسم، فلا يُعدَّل.');
            }
            if (isset($changes['happened_on'])) {
                CustodyHandovers::refuseBefore($locked->handover, $changes['happened_on'], 'happened_on');
            }
            $locked->update($changes);
            // «بلا حسم» rests on المدير العام having been told the value.
            if ($locked->no_deduction_reason !== null && $locked->wasChanged('value')) {
                $this->notifier->waived($locked, $by);
            }
        });
    }

    /** «بلا حسم»: المدير العام is told, and has nothing to approve. */
    public function waive(CustodyIncident $incident, string $reason, User $by): void
    {
        CustodyReach::refuseOwn($by, (int) $incident->handover->employee_id);

        DB::transaction(function () use ($incident, $reason, $by): void {
            $locked = $this->locked($incident);
            if ($locked->liveDeduction()->exists()) {
                throw CustodyException::conflict(self::SETTLED);
            }
            if ($locked->no_deduction_reason !== null) {
                throw CustodyException::conflict('سُجّل بلا حسم من قبل.');
            }
            $locked->update(['no_deduction_reason' => $reason]);
            $this->notifier->waived($locked, $by);
        });
    }

    /** The incident as it stands once its item is locked, with its handover and item. */
    public function locked(CustodyIncident $incident): CustodyIncident
    {
        [, $handover] = $this->handovers->locked($incident->handover);

        return CustodyIncident::query()->lockForUpdate()->findOrFail($incident->getKey())->setRelation('handover', $handover);
    }
}
