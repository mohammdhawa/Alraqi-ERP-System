<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\Custody\Support\Dollars;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Support\PermissionHolders;
use App\Shared\Support\NotificationEventCatalogue as Events;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every notification of custody (its design §11). Each goes after what it
 * tells of is committed, and one that fails undoes nothing.
 */
class CustodyNotifier
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly UnitManagers $managers,
    ) {}

    /** @param  Collection<int, CustodyHandover>  $handovers  one person's, recorded together */
    public function handed(Collection $handovers): void
    {
        $this->toHolder($handovers->first(), Events::CUSTODY_HANDED, self::named($handovers).'. راجعها ووقّع استلامها.');
    }

    public function corrected(CustodyHandover $handover): void
    {
        $this->toHolder($handover, Events::CUSTODY_CORRECTED, "{$handover->item->name}. راجعها ووقّع استلامها.");
    }

    /** @param  Collection<int, CustodyHandover>  $handovers  one person's, due the same morning */
    public function reminded(Collection $handovers): void
    {
        $body = $handovers->count() === 1 ? "{$handovers->first()->item->name}." : self::many($handovers->count()).' بانتظار توقيعك.';

        $this->toHolder($handovers->first(), Events::CUSTODY_REMINDER, $body);
    }

    public function returned(CustodyHandover $handover): void
    {
        $this->toHolder($handover, Events::CUSTODY_RETURNED, "{$handover->item->name}، الحالة: {$handover->return_condition->label()}.");
    }

    public function returnCorrected(CustodyHandover $handover): void
    {
        $this->toHolder($handover, Events::CUSTODY_RETURNED, "صُحّحت حالة {$handover->item->name}: {$handover->return_condition->label()}.");
    }

    public function objected(CustodyHandover $handover): void
    {
        $this->toFinance((int) $handover->employee_id, Events::CUSTODY_OBJECTED, "{$handover->employee->full_name}: {$handover->item->name}. {$handover->objection}", $handover);
    }

    /** Without a word of any deduction: none has been approved. */
    public function reported(CustodyIncident $incident): void
    {
        $this->toHolder(
            $incident->handover,
            Events::CUSTODY_REPORTED,
            "{$incident->handover->item->name}، {$incident->happened_on->toDateString()}.",
            $incident->kind === IncidentKind::Lost ? 'فُقدت عهدة' : 'تلف في عهدة',
        );
    }

    /** To المدير العام, unless it is theirs or their own doing. */
    public function waived(CustodyIncident $incident, User $by): void
    {
        $handover = $incident->handover;
        $body = "{$handover->employee->full_name}: {$handover->item->name}، القيمة ".Dollars::text($incident->value).". {$incident->no_deduction_reason}";

        if ((int) $this->managers->generalManager()?->getKey() !== (int) $handover->employee_id) {
            $this->toGeneralManager(Events::CUSTODY_WAIVED, $body, $by, null);
        }
    }

    /** To whoever proposed it, once المدير العام has decided. */
    public function decided(CustodyDeduction $deduction, ?string $refusal = null): void
    {
        $what = 'حسم '.Dollars::text($deduction->amount)." على {$deduction->incident->handover->employee->full_name}";
        $body = $refusal === null ? "اعتُمد {$what}." : "رُفض {$what}: {$refusal}";

        $this->send(array_filter([(int) $deduction->recorded_by]), Events::CUSTODY_DECIDED, $body, $deduction);
    }

    public function deducted(CustodyDeduction $deduction): void
    {
        $this->toHolder($deduction->incident->handover, Events::CUSTODY_DEDUCTION, self::line($deduction));
    }

    /** Of one that was approved: to those who knew of it, the reason not to the person it is about. */
    public function deductionCancelled(CustodyDeduction $deduction, ?User $by): void
    {
        $handover = $deduction->incident->handover;
        $this->toHolder($handover, Events::CUSTODY_DEDUCTION_CANCELLED, self::line($deduction));
        $this->toGeneralManager(
            Events::CUSTODY_DEDUCTION_CANCELLED,
            "{$handover->employee->full_name}، ".self::line($deduction)." {$deduction->cancel_reason}",
            $by,
            $deduction,
        );
    }

    /** An approved leaving: never why, nor anything else of what HR wrote. */
    public function leaving(EmployeeSeparation $record): void
    {
        $this->ofLeaver($record, static fn (string $name, string $many): string => "{$name}، آخر يوم عمل: {$record->last_day->toDateString()}. لديه {$many}.");
    }

    /** It may be collecting the laptop (plan K10). */
    public function leavingCancelled(EmployeeSeparation $record): void
    {
        $this->ofLeaver($record, static fn (string $name): string => "{$name} يبقى على رأس عمله.", 'أُلغي إنهاء خدمة موظف لديه عهد');
    }

    public function left(EmployeeSeparation $record): void
    {
        $this->ofLeaver($record, static fn (string $name, string $many): string => "انتهت خدمة {$name} وما زال لديه {$many}.", 'انتهت خدمة موظف لديه عهد');
    }

    /**
     * Nothing when they hold nothing. It points at what they hold, never at
     * the leaving, which Finance does not open.
     *
     * @param  Closure(string, string): string  $body  given their name and how much they hold
     */
    private function ofLeaver(EmployeeSeparation $record, Closure $body, ?string $title = null): void
    {
        $held = CustodyHandover::query()->open()->where('employee_id', $record->employee_id)->orderBy('id')->get();

        if ($held->isNotEmpty()) {
            $this->toFinance((int) $record->employee_id, Events::CUSTODY_LEAVER, $body($record->employee->full_name, self::many($held->count())), $held->first(), $title);
        }
    }

    private static function line(CustodyDeduction $deduction): string
    {
        return "{$deduction->incident->handover->item->name}: ".Dollars::text($deduction->amount).'.';
    }

    /** «غرض، غرضان، 3 أغراض، 11 غرضاً». */
    public static function many(int $count): string
    {
        return match (true) {
            $count === 1 => 'غرض واحد',
            $count === 2 => 'غرضان',
            $count <= 10 => "{$count} أغراض",
            default      => "{$count} غرضاً",
        };
    }

    /** @param  Collection<int, CustodyHandover>  $handovers */
    private static function named(Collection $handovers): string
    {
        return $handovers->count() === 1 ? $handovers->first()->item->name : self::many($handovers->count());
    }

    private function toHolder(CustodyHandover $handover, string $type, string $body, ?string $title = null): void
    {
        $this->send($this->accountsOf((int) $handover->employee_id), $type, $body, $handover, $title);
    }

    /** Everyone who records custody, but the person it is about. */
    private function toFinance(int $aboutId, string $type, string $body, Model $about, ?string $title = null): void
    {
        $holders = PermissionHolders::of(CustodyReach::MANAGE)
            ->reject(static fn (User $holder): bool => CustodyReach::isOwn($holder, $aboutId));

        $this->send($holders->modelKeys(), $type, $body, $about, $title);
    }

    /** But of what they did themself. A deduction opens only for whoever decided it, unless they read custody. */
    private function toGeneralManager(string $type, string $body, ?User $by, ?CustodyDeduction $about): void
    {
        $generalManager = $this->managers->generalManager();
        if ($generalManager === null || (int) $by?->employee_id === (int) $generalManager->getKey()) {
            return;
        }
        $opens = $about?->approval?->steps->contains('approver_id', $generalManager->getKey()) === true;

        $this->send($this->accountsOf((int) $generalManager->getKey()), $type, $body, $opens ? $about : null);
    }

    /** @return list<int> */
    private function accountsOf(int $employeeId): array
    {
        return User::query()->where('employee_id', $employeeId)->pluck('id')->map(intval(...))->all();
    }

    /** @param  array<int, int>  $users */
    private function send(array $users, string $type, string $body, ?Model $about, ?string $title = null): void
    {
        $this->later(fn () => $this->notifications->sendToUsers($users, $title ?? (string) Events::labelOf($type), $body, $type, $about));
    }

    private function later(Closure $send): void
    {
        DB::afterCommit(static fn () => rescue($send));
    }
}
