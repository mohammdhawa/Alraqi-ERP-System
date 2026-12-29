<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Exceptions\PaperException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Modules\HR\Support\PaperDetails;
use App\Modules\HR\Support\PaperReach;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Papers employees send, until HR decides (employee file design §5). Nothing
 * here is on the record; accepting puts it there, over the same file.
 *
 * Every change locks the employee's row and then re-reads the upload, so of
 * two acts on one paper the first stands and the second is told so.
 */
class PaperUploads
{
    public const PERMISSION = 'hr.papers.manage';

    public const MAX_WAITING = 20;

    /** A rejected paper's file is kept this long, and the paper shown to its sender. */
    public const KEEP_REJECTED_DAYS = 30;

    public const DECIDED = 'سبق البت في هذه الورقة.';

    public function __construct(
        private readonly EmployeePapers $papers,
        private readonly PaperFiles $files,
        private readonly PaperNotifier $notifier,
    ) {}

    /** A one-copy type sent again withdraws the one waiting. */
    public function send(Employee $employee, PaperDetails $details, UploadedFile $file, User $by): EmployeePaperUpload
    {
        $stored = $this->files->store($file, $employee);

        try {
            [$upload, $withdrawn] = DB::transaction(function () use ($employee, $details, $stored, $by): array {
                $this->papers->lock($employee);

                $superseded = $details->type->hasOneCopy()
                    ? $employee->paperUploads()->waiting()->where('type', $details->type)->get()
                    : collect();

                if ($employee->paperUploads()->waiting()->count() - $superseded->count() >= self::MAX_WAITING) {
                    throw new PaperException('لديك '.self::MAX_WAITING.' ورقة بانتظار المراجعة.');
                }

                $paths = $superseded->map(fn (EmployeePaperUpload $old): ?string => $this->withdrawn($old))->all();

                return [$employee->paperUploads()->create([
                    ...$details->columns(),
                    ...$stored,
                    'uploaded_by' => $by->getKey(),
                ]), $paths];
            });
        } catch (Throwable $e) {
            $this->files->delete($stored['file_path']);

            throw $e;
        }

        $this->files->delete(...$withdrawn);

        return $upload;
    }

    public function withdraw(EmployeePaperUpload $upload): void
    {
        $path = DB::transaction(fn (): ?string => $this->withdrawn($this->stillWaiting($upload)));

        $this->files->delete($path);
    }

    /**
     * What waits for this reviewer: in their scope by the employee's unit
     * today, of a type they read, and never their own.
     *
     * @return Builder<EmployeePaperUpload>
     */
    public function waitingFor(User $user): Builder
    {
        $scope = RequestRowScopes::forUser($user, self::PERMISSION);

        return PaperReach::readable(EmployeePaperUpload::query()->waiting(), $user)
            ->whereHas('employee', static fn (Builder $employee) => $scope->applyTo($employee))
            ->when($user->employee_id !== null, static fn (Builder $query) => $query->where('employee_id', '!=', $user->employee_id));
    }

    /** Puts it on the record as HR gives its details; what the employee wrote stays here. */
    public function accept(EmployeePaperUpload $upload, PaperDetails $details, User $by, ?int $replacesId = null): EmployeeDocument
    {
        $this->refuseReviewer($upload, $by);
        $this->papers->refuseHidden($upload->employee, $details->type, $by);

        return DB::transaction(function () use ($upload, $details, $by, $replacesId): EmployeeDocument {
            $waiting = $this->stillWaiting($upload);
            $paper = $this->papers->file(
                $waiting->employee,
                $details,
                $waiting->only(['file_path', 'original_name', 'mime_type', 'size_bytes']),
                $waiting->uploaded_by,
                $replacesId,
            );

            $this->decide($waiting, $by, ['status' => PaperUploadStatus::Accepted, 'employee_document_id' => $paper->getKey()]);
            $this->notifier->accepted($waiting);

            return $paper;
        });
    }

    /** Its file goes after `KEEP_REJECTED_DAYS` (`PaperReminders`); the row and the reason stay. */
    public function reject(EmployeePaperUpload $upload, string $reason, User $by): void
    {
        $this->refuseReviewer($upload, $by);

        DB::transaction(function () use ($upload, $reason, $by): void {
            $waiting = $this->stillWaiting($upload);
            $this->decide($waiting, $by, ['status' => PaperUploadStatus::Rejected, 'rejection_reason' => $reason]);
            $this->notifier->rejected($waiting);
        });
    }

    /** @throws PaperException their own, or of a type they may not read */
    public function refuseReviewer(EmployeePaperUpload $upload, User $by): void
    {
        abort_if($upload->employee === null, 404); // their record was deleted; only an administrator gets here

        $this->papers->refuseOwn($upload->employee, $by);
        $this->papers->refuseHidden($upload->employee, $upload->type, $by);
    }

    /** @param  array<string, mixed>  $outcome */
    private function decide(EmployeePaperUpload $upload, User $by, array $outcome): void
    {
        $upload->update([...$outcome, 'decided_by' => $by->getKey(), 'decided_at' => now()]);
    }

    /** Marks it withdrawn; answers the file to delete once that is saved. */
    private function withdrawn(EmployeePaperUpload $upload): ?string
    {
        $path = $upload->file_path;
        $upload->update(['status' => PaperUploadStatus::Withdrawn, 'decided_at' => now(), 'file_path' => null]);

        return $path;
    }

    /** @throws PaperException it was decided or withdrawn meanwhile */
    private function stillWaiting(EmployeePaperUpload $upload): EmployeePaperUpload
    {
        $this->papers->lock($upload->employee);
        $now = EmployeePaperUpload::query()->whereKey($upload->getKey())->lockForUpdate()->firstOrFail();

        if ($now->status !== PaperUploadStatus::Waiting) {
            throw PaperException::conflict(self::DECIDED);
        }

        return $now;
    }
}
