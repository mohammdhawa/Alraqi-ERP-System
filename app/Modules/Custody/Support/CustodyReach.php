<?php

declare(strict_types=1);

namespace App\Modules\Custody\Support;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\HR\Models\Employee;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Support\RowScope;

/**
 * Who reads custody and who records it (custody design §9).
 *
 * NOBODY WRITES ON THEIR OWN, the administrator included, which is why it is
 * not a policy: `Gate::before` lets an administrator past every one.
 */
final class CustodyReach
{
    public const MANAGE = 'custody.manage';

    public const VIEW = 'custody.view';

    public static function manages(User $user): bool
    {
        return $user->hasPermission(self::MANAGE);
    }

    public static function reads(User $user): bool
    {
        return self::manages($user) || $user->hasPermission(self::VIEW);
    }

    /** @throws CustodyException */
    public static function ensureReads(User $user): void
    {
        if (! self::reads($user)) {
            throw CustodyException::forbidden('ليس لديك الصلاحيات الكافية لتنفيذ هذا الإجراء.');
        }
    }

    /** Whose custody they read: an item moves between units, so whoever records it reads it all. */
    public static function scope(User $user): RowScope
    {
        return self::manages($user) ? RowScope::all() : RequestRowScopes::forUser($user, self::VIEW);
    }

    public static function readsEmployee(User $user, Employee $employee): bool
    {
        return self::scope($user)->covers($employee->department_id === null ? null : (int) $employee->department_id);
    }

    public static function isOwn(?User $user, ?int $employeeId): bool
    {
        return $employeeId !== null && $user?->employee_id !== null && (int) $user->employee_id === $employeeId;
    }

    /** @throws CustodyException */
    public static function refuseOwn(User $user, ?int $employeeId): void
    {
        if (self::isOwn($user, $employeeId)) {
            throw CustodyException::forbidden(CustodyException::OWN);
        }
    }
}
