<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * The employee file's morning (employee file design §5 rule 5, §7): each
 * expiry told to its employee once when 30 days or less are left and once when
 * the date comes; HR told how many, and how many papers wait for them; and the
 * files of papers rejected 30 days ago deleted.
 */
class PaperReminders
{
    public function __construct(
        private readonly PaperStatusList $status,
        private readonly PaperUploads $uploads,
        private readonly PaperNotifier $notifier,
        private readonly PaperFiles $files,
    ) {}

    /** @return array{expiring: int, expired: int, hr: int, files_deleted: int} */
    public function run(string $today): array
    {
        $soon = Carbon::parse($today)->addDays(EmployeeDocument::EXPIRING_DAYS)->toDateString();

        $expiring = $this->due('expiry_soon_notified_at')->whereDate('expires_at', '>', $today)->whereDate('expires_at', '<=', $soon)->get();
        $expired = $this->due('expiry_notified_at')->whereDate('expires_at', '<=', $today)->get();

        foreach ($expiring as $paper) {
            $this->mark($paper, 'expiry_soon_notified_at');
            $this->notifier->expiring($paper);
        }

        foreach ($expired as $paper) {
            $this->mark($paper, 'expiry_notified_at');
            $this->notifier->expired($paper);
        }

        return [
            'expiring'      => $expiring->count(),
            'expired'       => $expired->count(),
            'hr'            => $this->tellHr($today, [...$expiring->modelKeys(), ...$expired->modelKeys()]),
            'files_deleted' => $this->deleteRejectedFiles(),
        ];
    }

    /** @return Builder<EmployeeDocument> current papers of whoever works here, not yet told */
    private function due(string $column): Builder
    {
        return EmployeeDocument::query()->current()->whereNull($column)
            ->whereHas('employee', static fn (Builder $employee) => $employee->employed())->orderBy('id');
    }

    /** Bookkeeping, so past the audit trail; and first, so that a failure never repeats a reminder every morning. */
    private function mark(EmployeeDocument $paper, string $column): void
    {
        EmployeeDocument::query()->whereKey($paper->getKey())->toBase()->update([$column => now()]);
    }

    /**
     * On a morning with something new for them, the count of all that stands
     * as their status page shows it; and what waits for their review.
     *
     * @param  list<int>  $new
     * @return int how many were told of expiries
     */
    private function tellHr(string $today, array $new): int
    {
        $told = 0;

        foreach ($this->holders() as $holder) {
            $dated = $new === [] ? new Collection : $this->status->datedFor($holder, $today)->get();

            if ($dated->contains(static fn (EmployeeDocument $paper): bool => in_array($paper->getKey(), $new, true))) {
                $expired = $dated->filter(static fn (EmployeeDocument $paper): bool => $paper->expiryOn($today) === 'expired')->count();
                $this->notifier->hrExpiring($holder, $dated->count() - $expired, $expired);
                $told++;
            }

            $waiting = $this->uploads->waitingFor($holder)->count();

            if ($waiting > 0) {
                $this->notifier->hrWaiting($holder, $waiting);
            }
        }

        return $told;
    }

    /** @return Collection<int, User> active employees' accounts that hold the permission; the administrator's bypass is not a grant */
    private function holders(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('employee')
            ->whereHas('roles.permissions', static fn (Builder $query) => $query->where('name', PaperUploads::PERMISSION))
            ->orderBy('id')->get()
            ->filter(static fn (User $user): bool => ! $user->isSuperAdmin() && $user->hasPermission(PaperUploads::PERMISSION));
    }

    /** The row and its reason stay. A file any paper on the record points at, removed ones included, is never deleted. */
    private function deleteRejectedFiles(): int
    {
        $rejected = EmployeePaperUpload::query()
            ->where('status', PaperUploadStatus::Rejected)
            ->whereNotNull('file_path')
            ->where('decided_at', '<=', now()->subDays(PaperUploads::KEEP_REJECTED_DAYS))
            ->whereNotIn('file_path', EmployeeDocument::withTrashed()->whereNotNull('file_path')->select('file_path'))
            ->get();

        foreach ($rejected as $upload) {
            $path = $upload->file_path;
            $upload->update(['file_path' => null]);
            $this->files->delete($path);
        }

        return $rejected->count();
    }
}
