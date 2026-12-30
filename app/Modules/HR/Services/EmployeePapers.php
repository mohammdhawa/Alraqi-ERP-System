<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Exceptions\PaperException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Support\PaperDetails;
use App\Modules\HR\Support\PaperReach;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writes the papers on an employee's record (employee file design §4): HR's
 * own, and those it accepts (`PaperUploads`). The caller has checked the
 * permission over the employee; what holds for everyone is here.
 *
 * NOBODY WRITES ON THEIR OWN RECORD, the administrator included, which is why
 * it is not a policy: `Gate::before` lets an administrator past every one.
 */
class EmployeePapers
{
    public function __construct(private readonly PaperFiles $files) {}

    public function add(Employee $employee, PaperDetails $details, UploadedFile $file, User $by, ?int $replacesId = null): EmployeeDocument
    {
        $this->refuseOwn($employee, $by);
        $this->refuseHidden($employee, $details->type, $by);

        $stored = $this->files->store($file, $employee);

        try {
            return DB::transaction(fn (): EmployeeDocument => $this->file($employee, $details, $stored, (int) $by->getKey(), $replacesId));
        } catch (Throwable $e) {
            $this->files->delete($stored['file_path']);

            throw $e;
        }
    }

    /**
     * The record's row alone, over a file already stored, inside the caller's
     * transaction. A one-copy type replaces the current paper by itself;
     * another replaces the one named, if any.
     *
     * @param  array{file_path: string, original_name: ?string, mime_type: ?string, size_bytes: ?int}  $file
     */
    public function file(Employee $employee, PaperDetails $details, array $file, ?int $uploadedBy, ?int $replacesId = null): EmployeeDocument
    {
        $this->lock($employee);

        $replaced = $details->type->hasOneCopy()
            ? $this->currentOf($employee, $details->type)->get()
            : ($replacesId === null ? collect() : collect([$this->replaceable($employee, $details->type, $replacesId)]));

        $paper = EmployeeDocument::create([
            'employee_id' => $employee->getKey(),
            ...$details->columns(),
            ...$file,
            'uploaded_by' => $uploadedBy,
        ]);

        $replaced->each->update(['replaced_by_id' => $paper->getKey()]);
        $this->moveContract($replaced->pluck('id')->all(), (int) $paper->getKey());

        return $paper;
    }

    public function correct(EmployeeDocument $paper, PaperDetails $details, User $by): EmployeeDocument
    {
        $this->refuse($paper, $by);
        $this->refuseHidden($paper->employee, $details->type, $by);

        return DB::transaction(function () use ($paper, $details): EmployeeDocument {
            $this->lock($paper->employee);
            $this->reread($paper);

            if ($details->type !== $paper->type) {
                $this->refuseTypeChange($paper, $details->type);
            }

            $paper->fill($details->columns());

            if ($paper->isDirty('expires_at')) {
                $paper->fill(['expiry_soon_notified_at' => null, 'expiry_notified_at' => null]);
            }

            $paper->save();

            return $paper;
        });
    }

    /** Soft, and the file stays: what it replaced goes to what replaced it, so the newest left is current. */
    public function remove(EmployeeDocument $paper, string $reason, User $by): void
    {
        $this->refuse($paper, $by);

        DB::transaction(function () use ($paper, $reason): void {
            $this->lock($paper->employee);
            $this->reread($paper);

            $before = $paper->replaces()->orderByDesc('id')->get();
            $this->moveContract([$paper->getKey()], $paper->replaced_by_id ?? $before->first()?->getKey());
            $before->each->update(['replaced_by_id' => $paper->replaced_by_id]);
            $paper->update(['removal_reason' => $reason]);
            $paper->delete();
        });
    }

    /** @throws PaperException */
    public function refuseOwn(Employee $employee, User $by): void
    {
        if ($by->employee_id !== null && (int) $by->employee_id === (int) $employee->getKey()) {
            throw PaperException::forbidden(PaperException::OWN);
        }
    }

    /** @throws PaperException */
    public function refuseHidden(Employee $employee, EmployeeDocumentType $type, User $by): void
    {
        if (! PaperReach::mayRead($by, $type, $employee)) {
            throw PaperException::forbidden(PaperException::TYPE);
        }
    }

    /** One writer of a person's papers at a time: two would each find the same current paper. */
    public function lock(Employee $employee): void
    {
        Employee::withTrashed()->whereKey($employee->getKey())->lockForUpdate()->first();
    }

    private function refuse(EmployeeDocument $paper, User $by): void
    {
        $this->refuseOwn($paper->employee, $by);
        $this->refuseHidden($paper->employee, $paper->type, $by);

        if (! $paper->isManageable()) {
            throw new PaperException('لا تُعدَّل هذه الورقة من هنا.');
        }
    }

    private function reread(EmployeeDocument $paper): void
    {
        if ($paper->refresh()->trashed()) {
            throw PaperException::conflict('أُزيلت هذه الورقة من الملف.');
        }
    }

    /**
     * A contract whose signed copy these were points at this one, or at none (contracts design §4.3).
     *
     * @param  array<int, mixed>  $from
     */
    private function moveContract(array $from, ?int $to): void
    {
        EmployeeContract::query()->whereIn('employee_document_id', $from)->get()->each->update(['employee_document_id' => $to]);
    }

    private function refuseTypeChange(EmployeeDocument $paper, EmployeeDocumentType $to): void
    {
        $message = match (true) {
            $paper->replaced_by_id !== null || $paper->replaces()->exists()            => 'لا يُغيَّر نوع ورقة لها نسخ سابقة أو أحدث.',
            $to->hasOneCopy() && $this->currentOf($paper->employee, $to)->exists()     => 'في الملف ورقة حالية من هذا النوع. أزلها أولاً.',
            EmployeeContract::query()->where('employee_document_id', $paper->getKey())->exists() => 'هذه نسخة عقد مسجَّل. غيّر نسخة العقد أولاً.',
            default                                                                    => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['type' => $message]);
        }
    }

    private function replaceable(Employee $employee, EmployeeDocumentType $type, int $id): EmployeeDocument
    {
        $paper = $this->currentOf($employee, $type)->find($id);

        if ($paper === null || ! $paper->isManageable()) {
            throw ValidationException::withMessages(['replaces_id' => 'الورقة المستبدلة يجب أن تكون ورقة حالية من النوع نفسه في ملف الموظف.']);
        }

        return $paper;
    }

    /** @return Builder<EmployeeDocument> */
    private function currentOf(Employee $employee, EmployeeDocumentType $type): Builder
    {
        return EmployeeDocument::query()->current()->where('employee_id', $employee->getKey())->where('type', $type);
    }
}
