<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Support\SignedText;
use App\Modules\Documents\Enums\Confirmation;
use App\Modules\Documents\Exceptions\SignatureRequiredException;
use App\Modules\Documents\Services\Signatures;
use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * What the employee says of what was handed to them (custody design §5.2).
 * Theirs alone: another's is not found, whoever asks.
 */
class CustodyAnswers
{
    public function __construct(
        private readonly CustodyItems $items,
        private readonly Signatures $signatures,
        private readonly CustodyNotifier $notifier,
    ) {}

    /**
     * All of them or none, and only as they read when they were shown.
     *
     * @param  array<int, string>  $versions  by handover
     *
     * @throws SignatureRequiredException no signature drawn yet (428)
     */
    public function sign(Employee $me, User $by, array $versions, Confirmation $how, ?string $password): void
    {
        $handovers = $this->mine($me, array_keys($versions));
        $handovers->each(self::refuseUnlessAwaiting(...));

        // The password before the pad, as with documents: a 428 sends the
        // caller to draw a permanent signature.
        if ($how === Confirmation::Password && ! Hash::check((string) $password, (string) $by->password)) {
            throw CustodyException::refused('كلمة المرور غير صحيحة.');
        }
        $signature = $this->signatures->current($me) ?? throw new SignatureRequiredException;

        DB::transaction(function () use ($handovers, $versions, $how, $signature): void {
            $items = $this->items->lock($handovers->pluck('item_id')->all());
            $locked = CustodyHandover::query()->whereKey($handovers->modelKeys())->orderBy('id')->lockForUpdate()->get();

            foreach ($locked as $handover) {
                $handover->setRelation('item', $items[$handover->item_id]);
                self::refuseUnlessAwaiting($handover);
                if (! hash_equals(SignedText::version($handover), $versions[$handover->getKey()])) {
                    throw CustodyException::conflict('تغيّرت التفاصيل. راجعها ثم وقّع.');
                }
            }
            foreach ($locked as $handover) {
                $handover->update([
                    'status'       => HandoverStatus::Signed,
                    'signed_at'    => now(),
                    'signature_id' => $signature->getKey(),
                    'confirmed_by' => $how,
                    'signed_text'  => SignedText::of($handover),
                ]);
            }
        });
    }

    /** It binds them to nothing, so it asks for no fingerprint (plan K5). The item stays with them until Finance settles it. */
    public function object(Employee $me, CustodyHandover $handover, string $reason): void
    {
        $this->mine($me, [$handover->getKey()]);

        DB::transaction(function () use ($handover, $reason): void {
            $item = $this->items->lockOne($handover->item);
            $locked = CustodyHandover::query()->lockForUpdate()->findOrFail($handover->getKey())->setRelation('item', $item);
            self::refuseUnlessAwaiting($locked);

            $locked->update(['status' => HandoverStatus::Objected, 'objection' => $reason, 'objected_at' => now()]);
            $this->notifier->objected($locked);
        });
    }

    /**
     * @param  array<int, int>  $ids
     * @return Collection<int, CustodyHandover>
     */
    private function mine(Employee $me, array $ids): Collection
    {
        $handovers = CustodyHandover::query()->whereKey($ids)->where('employee_id', $me->getKey())->get();
        abort_unless($handovers->count() === count($ids), 404);

        return $handovers;
    }

    private static function refuseUnlessAwaiting(CustodyHandover $handover): void
    {
        if ($handover->status !== HandoverStatus::Awaiting) {
            throw CustodyException::conflict($handover->status === HandoverStatus::Objected
                ? 'اعترضت على هذه العهدة. تُصحَّح ثم توقّعها.'
                : 'لم تعد هذه العهدة بانتظار توقيعك.');
        }
    }
}
