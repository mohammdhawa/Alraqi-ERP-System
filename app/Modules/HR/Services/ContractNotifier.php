<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Support\ContractHistory;
use App\Shared\Support\NotificationEventCatalogue as Events;
use Illuminate\Support\Facades\DB;

/**
 * Every notification of the contracts (contracts design §6). An employee is
 * never told that their manager was asked. An inactive account receives nothing.
 */
class ContractNotifier
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function expiring(EmployeeContract $contract): void
    {
        $this->toEmployee((int) $contract->employee_id, Events::CONTRACT_EXPIRING, "ينتهي عقدك في {$contract->ends_on->toDateString()}.", $contract);
    }

    public function opinionWanted(Employee $manager, EmployeeContract $contract): void
    {
        $this->toEmployee(
            (int) $manager->getKey(),
            Events::CONTRACT_OPINION_WANTED,
            "ينتهي عقد {$contract->employee->full_name} في {$contract->ends_on->toDateString()}.",
            $contract,
        );
    }

    /** After the renewal commits, and whatever becomes of the message: what is recorded stays, its signed copy included. */
    public function renewed(EmployeeContract $renewal): void
    {
        DB::afterCommit(fn () => rescue(fn () => $this->toEmployee(
            (int) $renewal->employee_id,
            Events::CONTRACT_RENEWED,
            "يبدأ عقدك الجديد في {$renewal->starts_on->toDateString()}.",
            $renewal,
        )));
    }

    /** HR's names nobody and points at nothing. */
    public function hr(User $holder, int $ending, int $ended): void
    {
        $type = Events::CONTRACTS_EXPIRING;

        $this->notifications->sendToUsers(
            [(int) $holder->getKey()],
            (string) Events::labelOf($type),
            'تنتهي خلال '.ContractHistory::ENDING_DAYS." يوماً: {$ending}. انتهت دون تجديد: {$ended}.",
            $type,
        );
    }

    private function toEmployee(int $employeeId, string $type, string $body, EmployeeContract $about): void
    {
        $users = User::query()->where('employee_id', $employeeId)->pluck('id')->map(intval(...))->all();

        $this->notifications->sendToUsers($users, (string) Events::labelOf($type), $body, $type, $about);
    }
}
