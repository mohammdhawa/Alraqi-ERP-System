<?php

declare(strict_types=1);

namespace App\Modules\Documents\Services;

use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Enums\Confirmation;
use App\Modules\Documents\Enums\MarkKind;
use App\Modules\Documents\Exceptions\DocumentDecisionException;
use App\Modules\Documents\Exceptions\SignatureRequiredException;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentMark;
use App\Modules\Documents\Models\EmployeeSignature;
use App\Modules\Documents\Models\UnitStamp;
use App\Modules\HR\Models\Employee;
use App\Shared\Support\NotificationEventCatalogue;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * A manager's approval card (documents design §7.2, §10): the checks before
 * it, in the spec's order — the unit's stamp, the confirmation, the signature
 * — and the card itself. Shared by deciding a step (`DocumentDecisions`) and
 * by the creator signing first while sending (`DocumentCreation`, owner
 * 2026-12-03), so both refuse in the same words.
 */
final class ApprovalCards
{
    public function __construct(
        private readonly UnitStamps $stamps,
        private readonly Signatures $signatures,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * The unit's current stamp, the confirmation and the signer's signature,
     * checked in that order. The password comes before the pad (owner's
     * ruling, 2026-12-01): a 428 sends the caller to draw a permanent
     * signature, so only the account's owner may reach it.
     *
     * With [$passwordAsField] a wrong password is answered under
     * `errors.password` (signing first while sending, where the client must
     * tell it from the form's own refusals); deciding keeps its `message`.
     *
     * @return array{UnitStamp, EmployeeSignature}
     *
     * @throws DocumentDecisionException
     * @throws SignatureRequiredException
     * @throws ValidationException a wrong password, with [$passwordAsField]
     */
    public function check(Employee $signer, Department $unit, User $actor, Confirmation $by, ?string $password, bool $passwordAsField = false): array
    {
        $stamp = $this->stamps->current($unit) ?? $this->refuseForMissingStamp($signer, $unit);

        if ($by === Confirmation::Password && ! Hash::check((string) $password, (string) $actor->password)) {
            $wrong = 'كلمة المرور غير صحيحة.';

            throw $passwordAsField
                ? ValidationException::withMessages(['password' => $wrong])
                : new DocumentDecisionException($wrong);
        }

        $signature = $this->signatures->current($signer) ?? throw new SignatureRequiredException;

        return [$stamp, $signature];
    }

    /**
     * The card on [step], after it: the next position is read under the
     * approval's lock, which the caller holds to the commit.
     */
    public function add(
        Document $document,
        ApprovalStep $step,
        MarkKind $kind,
        Employee $signer,
        Department $unit,
        UnitStamp $stamp,
        EmployeeSignature $signature,
        Confirmation $by,
        ?string $note,
        CarbonInterface $at,
    ): DocumentMark {
        return DocumentMark::create([
            'document_id'      => $document->getKey(),
            'position'         => (int) $document->marks()->max('position') + 1,
            'kind'             => $kind,
            'approval_step_id' => $step->getKey(),
            'employee_id'      => $signer->getKey(),
            'employee_name'    => $signer->full_name,
            'unit_id'          => $unit->getKey(),
            'unit_name'        => $unit->name,
            'stamp_id'         => $stamp->getKey(),
            'signature_id'     => $signature->getKey(),
            'decisive'         => $step->decisive,
            'note'             => $note,
            'confirmed_by'     => $by,
            'marked_at'        => $at,
        ]);
    }

    /**
     * D21.2: nothing is signed, and the system administrators are told once
     * per unit until a stamp is uploaded (`UnitStamps::replace()` forgets the
     * key).
     *
     * @throws DocumentDecisionException
     */
    private function refuseForMissingStamp(Employee $signer, Department $unit): never
    {
        if (Cache::add(UnitStamps::missingKey($unit), true)) {
            $admins = Role::query()->where('name', User::SUPER_ADMIN_ROLE)->first();

            if ($admins !== null) {
                $this->notifications->sendToRole(
                    $admins,
                    'ختم وحدة غير مرفوع',
                    "حاول {$signer->full_name} التوقيع باسم «{$unit->name}» ولا ختم لها بعد.",
                    type: NotificationEventCatalogue::DOCUMENT_STAMP_MISSING,
                    reference: $unit,
                );
            }
        }

        throw new DocumentDecisionException("لم يُرفع الختم الرسمي لوحدتك «{$unit->name}» بعد، ولا يمكن التوقيع قبل رفعه. تم إبلاغ مدير النظام.");
    }
}
