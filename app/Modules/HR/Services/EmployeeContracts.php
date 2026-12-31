<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Exceptions\ContractException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Support\ContractDetails;
use App\Modules\HR\Support\ContractHistory;
use App\Modules\HR\Support\PaperDetails;
use App\Shared\Support\RequestRowScopes;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writes employees' contracts (contracts design §4). The caller has checked
 * the permission over the employee; what holds for everyone is here.
 *
 * NOBODY WRITES THEIR OWN, the administrator included, which is why it is not
 * a policy: `Gate::before` lets an administrator past every one.
 *
 * Every write locks the employee and reads their contracts under the lock, so
 * two people recording at once cannot each miss the other's.
 */
class EmployeeContracts
{
    public const PERMISSION = 'hr.contracts.manage';

    public function __construct(
        private readonly EmployeePapers $papers,
        private readonly PaperFiles $files,
        private readonly ContractNotifier $notifier,
    ) {}

    /** Whether this user manages this person's contracts, and so reads HR's note and the manager's opinion: never their own. */
    public static function manages(User $user, Employee $employee): bool
    {
        return ! self::isOwn($user, $employee)
            && RequestRowScopes::forUser($user, self::PERMISSION)->covers($employee->department_id === null ? null : (int) $employee->department_id);
    }

    public function record(
        Employee $employee,
        ContractDetails $details,
        User $by,
        ?UploadedFile $file = null,
        ?int $paperId = null,
        bool $confirmed = false,
    ): EmployeeContract {
        return $this->withCopy($employee, $by, $file, $paperId, function (Closure $copy) use ($employee, $details, $by, $confirmed): EmployeeContract {
            $contract = new EmployeeContract([
                'employee_id' => $employee->getKey(),
                ...$details->columns(),
                'recorded_by' => $by->getKey(),
            ]);
            $before = self::historyOf($employee);
            $after = $before->with([...$before->all(), $contract]);

            $this->check($employee, $contract, $before, $after, $confirmed);

            $contract->employee_document_id = $copy();
            $contract->save();

            // Whoever was told theirs was ending is told it goes on (design §6).
            if ($after->last() === $contract && $before->last()?->notified_30_at !== null) {
                $this->notifier->renewed($contract);
            }

            return $contract;
        });
    }

    public function correct(EmployeeContract $contract, ContractDetails $details, User $by, bool $confirmed = false): EmployeeContract
    {
        $employee = $contract->employee;
        $this->refuseOwn($employee, $by);

        return DB::transaction(function () use ($contract, $details, $employee, $confirmed): EmployeeContract {
            $this->papers->lock($employee);
            $this->reread($contract);

            $before = self::historyOf($employee);
            $contract->fill($details->columns());
            $others = array_filter($before->all(), static fn (EmployeeContract $one): bool => ! $one->is($contract));

            $this->check($employee, $contract, $before, $before->with([...$others, $contract]), $confirmed);

            // A new last day has not been told to anyone.
            if ($contract->isDirty('ends_on')) {
                $contract->fill(['hr_60_notified_at' => null, 'notified_30_at' => null, 'ended_notified_at' => null]);
            }

            $contract->save();

            return $contract;
        });
    }

    /** Soft, and its signed copy stays on the record. */
    public function remove(EmployeeContract $contract, string $reason, User $by): void
    {
        $this->refuseOwn($contract->employee, $by);

        DB::transaction(function () use ($contract, $reason): void {
            $this->papers->lock($contract->employee);
            $this->reread($contract);

            $contract->update(['removal_reason' => $reason]);
            $contract->delete();
        });
    }

    /** Its signed copy, new or instead of the one it has, which stays on the record. */
    public function attach(EmployeeContract $contract, User $by, ?UploadedFile $file, ?int $paperId): EmployeeContract
    {
        return $this->withCopy($contract->employee, $by, $file, $paperId, function (Closure $copy) use ($contract): EmployeeContract {
            $this->reread($contract);
            $contract->update(['employee_document_id' => $copy()]);

            return $contract;
        });
    }

    /**
     * The papers that may be linked: this person's current contracts, on no
     * other contract, and not one they refused to sign.
     *
     * @return Builder<EmployeeDocument>
     */
    public function linkable(Employee $employee): Builder
    {
        return EmployeeDocument::query()->current()
            ->whereBelongsTo($employee)
            ->where('type', EmployeeDocumentType::Contract)
            ->whereNotIn('id', EmployeeContract::query()->whereNotNull('employee_document_id')->select('employee_document_id'))
            ->where(static fn (Builder $paper) => $paper
                ->whereNull('document_id')
                ->orWhereHas('document', static fn (Builder $document) => $document->where('status', '!=', DocumentStatus::Refused)))
            ->orderByDesc('id');
    }

    /**
     * Runs a write that may come with a signed copy, under the employee's
     * lock. `$write` is handed what gives the copy's id, to call once the
     * contract itself has passed. A failure leaves no file.
     *
     * @param  Closure(Closure(): ?int): EmployeeContract  $write
     */
    private function withCopy(Employee $employee, User $by, ?UploadedFile $file, ?int $paperId, Closure $write): EmployeeContract
    {
        $this->refuseOwn($employee, $by);

        if ($file !== null || $paperId !== null) {
            $this->papers->refuseHidden($employee, EmployeeDocumentType::Contract, $by);
        }

        $stored = $file === null ? null : $this->files->store($file, $employee);

        try {
            return DB::transaction(function () use ($employee, $by, $stored, $paperId, $write): EmployeeContract {
                $this->papers->lock($employee);

                return $write(fn (): ?int => match (true) {
                    $stored !== null  => (int) $this->papers->file($employee, $this->paperDetails(), $stored, (int) $by->getKey())->getKey(),
                    $paperId !== null => $this->linked($employee, $paperId),
                    default           => null,
                });
            });
        } catch (Throwable $e) {
            $this->files->delete($stored['file_path'] ?? null);

            throw $e;
        }
    }

    private function paperDetails(): PaperDetails
    {
        return new PaperDetails(EmployeeDocumentType::Contract, null, null, null, null);
    }

    private function linked(Employee $employee, int $paperId): int
    {
        if (! $this->linkable($employee)->whereKey($paperId)->exists()) {
            throw ValidationException::withMessages(['employee_document_id' => 'اختر عقد عمل حالياً في ملف الموظف، غير مرتبط بعقد آخر.']);
        }

        return $paperId;
    }

    /** As it is under the lock. */
    private static function historyOf(Employee $employee): ContractHistory
    {
        return ContractHistory::of($employee->load('pastPeriods'), $employee->contracts()->get());
    }

    /** @throws ValidationException */
    private function check(Employee $employee, EmployeeContract $contract, ContractHistory $before, ContractHistory $after, bool $confirmed): void
    {
        foreach ($after->all() as $other) {
            if ($other !== $contract && $other->starts_on->isSameDay($contract->starts_on)) {
                throw ValidationException::withMessages(['starts_on' => 'لهذا الموظف عقد آخر يبدأ في هذا اليوم.']);
            }
        }

        // Only the one that counts: an older open contract may still be entered.
        if ($after->last() === $contract && $after->lacksEndFor($employee->employment_type)) {
            throw ValidationException::withMessages(['ends_on' => 'الموظف متعاقد، فلعقده تاريخ نهاية.']);
        }

        if ($confirmed) {
            return;
        }

        $shortened = $after->shortenedFrom($before);

        if ($shortened !== []) {
            throw ValidationException::withMessages(['confirm_shortening' => array_map(static fn (array $one): string => sprintf(
                'سينتهي العقد الذي بدأ في %s في %s بدل %s. أكّد ذلك للمتابعة.',
                $one['contract']->starts_on->toDateString(),
                $one['to'],
                $one['from'] ?? 'أن يبقى مفتوحاً',
            ), $shortened)]);
        }
    }

    private function reread(EmployeeContract $contract): void
    {
        if ($contract->refresh()->trashed()) {
            throw ContractException::conflict('أُزيل هذا العقد.');
        }
    }

    private function refuseOwn(Employee $employee, User $by): void
    {
        if (self::isOwn($by, $employee)) {
            throw ContractException::forbidden(ContractException::OWN);
        }
    }

    private static function isOwn(User $user, Employee $employee): bool
    {
        return $user->employee_id !== null && (int) $user->employee_id === (int) $employee->getKey();
    }
}
