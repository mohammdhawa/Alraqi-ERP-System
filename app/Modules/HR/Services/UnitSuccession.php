<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Exceptions\ManagerIsLeavingException;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Exceptions\SeparationException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Validation\ValidationException;

/**
 * What becomes of the unit someone who leaves manages (end-of-service design
 * §5): the one thing that stops a leaving from being recorded.
 */
class UnitSuccession
{
    public function unitOf(Employee $employee): ?Department
    {
        return Department::query()->where('manager_id', $employee->getKey())->orderBy('id')->first();
    }

    /** Why this person cannot take this unit now, or null when they can. */
    public function refusal(Employee $next, Department $unit): ?string
    {
        if ($next->trashed() || $next->status !== EmployeeStatus::Active) {
            return 'المدير الجديد ليس على رأس عمله.';
        }
        $other = Department::otherUnitManagedBy((int) $next->getKey(), (int) $unit->getKey());
        if ($other !== null) {
            return "المدير الجديد يدير وحدة «{$other->name}»، ولا يدير الموظف أكثر من وحدة واحدة.";
        }

        return $next->separations()->open()->exists() ? ManagerIsLeavingException::MESSAGE : null;
    }

    /**
     * The choice about the unit this person manages, checked. Someone who
     * names themself is not told that they are leaving: closing leaves the post
     * empty instead, and tells HR.
     *
     * @return ?Department the unit, or null when they manage none
     *
     * @throws SeparationException|ValidationException
     */
    public function check(Employee $leaver, ?int $nextManagerId, bool $leaveVacant, User $by): ?Department
    {
        $unit = $this->unitOf($leaver);

        if ($unit === null) {
            return $nextManagerId === null && ! $leaveVacant ? null : self::invalid('هذا الموظف لا يدير وحدة.');
        }
        if ($unit->level === DepartmentLevel::GeneralAdministration) {
            throw SeparationException::refused(SeparationException::GENERAL_MANAGER);
        }
        if (($nextManagerId !== null) === $leaveVacant) {
            return self::invalid("يدير وحدة «{$unit->name}». اختر مديرها الجديد أو أن تبقى شاغرة.");
        }
        if ($nextManagerId === (int) $leaver->getKey()) {
            return self::invalid('اختر مديراً غير الموظف نفسه.');
        }

        $refusal = $nextManagerId === null ? null : $this->refusal(Employee::query()->findOrFail($nextManagerId), $unit);

        if ($refusal === ManagerIsLeavingException::MESSAGE && EmployeeSeparations::isOwn($by, (int) $nextManagerId)) {
            return $unit;
        }

        return $refusal === null ? $unit : self::invalid($refusal);
    }

    /**
     * The unit, as it was chosen when the leaving was recorded. A successor who
     * cannot take it by now leaves it empty rather than stopping the closing;
     * a unit given to someone else meanwhile stays theirs.
     *
     * @return ?array{id: int, name: string, manager_id: ?int, manager_name: ?string, vacant: bool, unavailable: bool}
     */
    public function handOver(EmployeeSeparation $record): ?array
    {
        $unit = $this->unitOf($record->employee);
        if ($unit === null) {
            return null;
        }
        $chosen = $record->nextManager;
        $next = $chosen !== null && $this->refusal($chosen, $unit) === null ? $chosen : null;
        $unit->update(['manager_id' => $next?->getKey()]);

        return [
            'id'           => (int) $unit->getKey(),
            'name'         => $unit->name,
            'manager_id'   => $next === null ? null : (int) $next->getKey(),
            'manager_name' => $next?->full_name,
            'vacant'       => $next === null,
            'unavailable'  => $next === null && $record->leave_vacant !== true,
        ];
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['next_manager_id' => $message]);
    }
}
