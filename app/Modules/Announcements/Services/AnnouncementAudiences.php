<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Services;

use App\Modules\Announcements\Enums\AnnouncementAudience;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who an announcement reaches (D26.2, §K), resolved once, when it is sent:
 *
 * - All: every active account linked to a non-deleted employee;
 * - Managers: the active account of the manager of every active unit (the
 *   root's manager whatever its flag, as `UnitManagers` counts them);
 * - Unit: the active accounts of the employees of the unit and of every unit
 *   under it, whatever the flag of the units in between.
 *
 * The sender is left out. Employment status is not consulted: whether a person
 * uses the system is the account's flag, as `NotificationService` rules.
 * A handful of queries whatever the audience's size, never one per person.
 */
final class AnnouncementAudiences
{
    /**
     * @return array<int, int> user ids, ascending, each once
     */
    public function resolve(AnnouncementAudience $audience, ?int $unitId, User $sender): array
    {
        $employees = Employee::query()->select('employees.id');

        match ($audience) {
            AnnouncementAudience::All      => null,
            AnnouncementAudience::Managers => $employees->whereIn('employees.id', Department::query()
                ->whereNotNull('manager_id')
                ->where(static fn (Builder $query) => $query
                    ->where('is_active', true)
                    ->orWhere('level', DepartmentLevel::GeneralAdministration->value))
                ->select('manager_id')),
            AnnouncementAudience::Unit => $employees->whereIn('employees.department_id', Department::subtreeIds([(int) $unitId])),
        };

        return User::query()
            ->where('users.is_active', true)
            ->whereIn('users.employee_id', $employees)
            ->whereKeyNot($sender->getKey())
            ->orderBy('users.id')
            ->pluck('users.id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }
}
