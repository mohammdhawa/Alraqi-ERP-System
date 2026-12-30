<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Whom HR's morning messages go to. */
final class PermissionHolders
{
    /** @return Collection<int, User> active employees' accounts that hold the permission; the administrator's bypass is not a grant */
    public static function of(string $permission): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('employee')
            ->whereHas('roles.permissions', static fn (Builder $query) => $query->where('name', $permission))
            ->orderBy('id')->get()
            ->filter(static fn (User $user): bool => ! $user->isSuperAdmin() && $user->hasPermission($permission));
    }
}
