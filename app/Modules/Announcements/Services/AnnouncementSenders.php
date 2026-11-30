<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Documents\Services\HrSenders;
use App\Modules\Documents\Services\UnitManagers;

/**
 * Who sends announcements besides the system administrator (D26.1): the HR
 * manager — the manager of the HR unit itself, while that unit is active.
 * A manager of a unit under HR does not (plan call 1), unlike documents sent
 * to employees (D29). The administrator passes through the super-admin
 * bypass of the `announcements.send` gate, not through here.
 */
final class AnnouncementSenders
{
    public function __construct(
        private readonly HrSenders $hr = new HrSenders,
        private readonly UnitManagers $managers = new UnitManagers,
    ) {}

    public function canSend(User $user): bool
    {
        $employee = $user->employee;

        if ($employee === null) {
            return false;
        }

        $hr = $this->hr->hrUnit();
        $unit = $this->managers->unitOf($employee);

        return $hr !== null && $unit !== null && $unit->is($hr);
    }
}
