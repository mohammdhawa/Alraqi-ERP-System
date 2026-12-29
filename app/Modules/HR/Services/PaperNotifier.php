<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Shared\Support\NotificationEventCatalogue as Events;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Every notification of the employee file (employee file design §7). One to an
 * employee names the type of paper, never a number, a reason or a file. An
 * inactive account receives nothing. What an act sends goes after it commits.
 */
class PaperNotifier
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function accepted(EmployeePaperUpload $upload): void
    {
        $this->afterCommit((int) $upload->employee_id, Events::PAPER_ACCEPTED, $upload->type->label(), $upload);
    }

    public function rejected(EmployeePaperUpload $upload): void
    {
        $this->afterCommit((int) $upload->employee_id, Events::PAPER_REJECTED, $upload->type->label(), $upload);
    }

    public function expiring(EmployeeDocument $paper): void
    {
        $this->toEmployee((int) $paper->employee_id, Events::PAPER_EXPIRING, "{$paper->type->label()} — تنتهي في {$paper->expires_at->toDateString()}.", $paper);
    }

    public function expired(EmployeeDocument $paper): void
    {
        $this->toEmployee((int) $paper->employee_id, Events::PAPER_EXPIRED, "{$paper->type->label()} — تاريخ انتهائها {$paper->expires_at->toDateString()}.", $paper);
    }

    public function hrExpiring(User $holder, int $expiring, int $expired): void
    {
        $this->toHolder($holder, Events::PAPERS_EXPIRING, "تقترب من الانتهاء: {$expiring}. انتهت: {$expired}.");
    }

    public function hrWaiting(User $holder, int $waiting): void
    {
        $this->toHolder($holder, Events::PAPERS_WAITING, "العدد: {$waiting}.");
    }

    /** HR's name nobody and point at nothing. */
    private function toHolder(User $holder, string $type, string $body): void
    {
        $this->notifications->sendToUsers([(int) $holder->getKey()], (string) Events::labelOf($type), $body, $type);
    }

    private function afterCommit(int $employeeId, string $type, string $body, Model $about): void
    {
        DB::afterCommit(fn () => $this->toEmployee($employeeId, $type, $body, $about));
    }

    private function toEmployee(int $employeeId, string $type, string $body, Model $about): void
    {
        $users = User::query()->where('employee_id', $employeeId)->pluck('id')->map(intval(...))->all();

        $this->notifications->sendToUsers($users, (string) Events::labelOf($type), $body, $type, $about);
    }
}
