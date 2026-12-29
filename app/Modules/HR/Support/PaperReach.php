<?php

declare(strict_types=1);

namespace App\Modules\HR\Support;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Resources\EmployeeResource;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Support\RowScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Who reads which type of paper (employee file design §8). A photo of an
 * identity card is the identity number, and a contract states the pay, so
 * each reads through the grant that shows the field itself, over the
 * employee's current unit. Whose papers a caller reads at all is the caller's
 * own question; this answers only the types.
 */
final class PaperReach
{
    public static function mayRead(User $user, EmployeeDocumentType $type, Employee $employee): bool
    {
        $departmentId = $employee->department_id === null ? null : (int) $employee->department_id;

        return (! $type->readsThroughSalary() || self::salary($user)->covers($departmentId))
            && (! $type->readsThroughIdentity() || self::identity($user)->covers($departmentId));
    }

    /**
     * Narrows a query over many employees' papers to the types this user
     * reads of each. Any model with a `type` and an `employee()` will do.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $papers
     * @return Builder<TModel>
     */
    public static function readable(Builder $papers, User $user): Builder
    {
        self::gate($papers, self::salary($user), static fn (EmployeeDocumentType $type): bool => $type->readsThroughSalary());
        self::gate($papers, self::identity($user), static fn (EmployeeDocumentType $type): bool => $type->readsThroughIdentity());

        return $papers;
    }

    /**
     * @param  Builder<Model>  $papers
     * @param  callable(EmployeeDocumentType): bool  $gated
     */
    private static function gate(Builder $papers, RowScope $scope, callable $gated): void
    {
        if ($scope->isUnrestricted()) {
            return;
        }

        $types = array_map(
            static fn (EmployeeDocumentType $type): int => $type->value,
            array_values(array_filter(EmployeeDocumentType::cases(), $gated)),
        );

        $papers->where(static fn (Builder $either) => $either
            ->whereNotIn($either->qualifyColumn('type'), $types)
            ->orWhereHas('employee', static fn (Builder $employee) => $scope->applyTo($employee)));
    }

    private static function salary(User $user): RowScope
    {
        return RequestRowScopes::forUser($user, EmployeeResource::VIEW_SALARY);
    }

    private static function identity(User $user): RowScope
    {
        return RequestRowScopes::forUser($user, EmployeeResource::VIEW_IDENTITY);
    }
}
