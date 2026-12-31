<?php

declare(strict_types=1);

namespace App\Modules\Requests\Support;

use App\Modules\Approvals\Enums\RejectionPolicy;
use App\Modules\Approvals\Enums\StepResolver;
use App\Modules\Approvals\Enums\StepStatus;
use App\Modules\Approvals\Exceptions\ApprovalException;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Approvals\Services\ApproverResolver;
use App\Modules\Approvals\Support\ApprovalRoute;
use App\Modules\Approvals\Support\StepDefinition;
use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\Requests\Models\AdministrativeRequestType;

/**
 * Who decides a request of one type, sent by one person (administrative
 * requests design §4). The engine skips a step that would be the requester's
 * own; when that would leave nobody it is المدير العام who decides, and for
 * المدير العام the HR manager.
 */
final class RequestRoute
{
    public const MANAGER = 'manager';

    public const HR = 'hr';

    public function __construct(
        private readonly ApproverResolver $resolver,
        private readonly UnitManagers $managers,
    ) {}

    /** @throws ApprovalException a post on it is vacant, in the engine's words */
    public function for(AdministrativeRequestType $type, Employee $requester): ApprovalRoute
    {
        $steps = array_map($this->step(...), $type->route);
        $others = array_filter($steps, fn (StepDefinition $step): bool => ! $this->resolver->resolve($step, $requester)->is($requester));

        if ($others === []) {
            $steps = [$this->isGeneralManager($requester) ? $this->step(self::HR) : StepDefinition::managerOf($this->topUnit())];
        }

        return ApprovalRoute::sequential(RejectionPolicy::Ends, ...$steps);
    }

    /** المدير العام has no manager to ask, so a type that asks only the manager is not for them. */
    public function offers(AdministrativeRequestType $type, Employee $requester): bool
    {
        return $type->route !== [self::MANAGER] || ! $this->isGeneralManager($requester);
    }

    public function isGeneralManager(Employee $employee): bool
    {
        return $this->managers->generalManager()?->is($employee) === true;
    }

    /**
     * HR's step of a built-in type goes to HR's manager, as they are now, or to
     * المدير العام. So does whichever step is left when HR's was skipped or never
     * asked: otherwise the HR manager could pick who decides their own request.
     */
    public function refusalToReassign(AdministrativeRequestType $type, ApprovalStep $step, Employee $to): ?string
    {
        if (! $type->isBuiltIn()) {
            return null;
        }
        $isHrs = static fn (ApprovalStep $one): bool => $one->resolver === StepResolver::UnitManager && $one->resolver_ref === self::hrUnitCode();
        $own = $isHrs($step);

        if (! $own && $step->approval->steps->contains(static fn (ApprovalStep $one): bool => $isHrs($one) && $one->status !== StepStatus::Skipped)) {
            return null;
        }
        $manager = Department::query()->where('code', self::hrUnitCode())->value('manager_id');

        if ((int) $manager === (int) $to->getKey() || $this->isGeneralManager($to)) {
            return null;
        }

        return $own
            ? 'خطوة الموارد البشرية لا تُسند إلا إلى مدير الموارد البشرية أو المدير العام.'
            : 'هذه الخطوة تحلّ محل خطوة الموارد البشرية، فلا تُسند إلا إلى مدير الموارد البشرية أو المدير العام.';
    }

    public static function hrUnitCode(): string
    {
        return (string) config('leave.hr_unit_code', 'HR');
    }

    /** @param  string|array{unit: int}  $entry */
    private function step(string|array $entry): StepDefinition
    {
        return match (true) {
            $entry === self::MANAGER => StepDefinition::directManager(),
            $entry === self::HR      => StepDefinition::unitManager(self::hrUnitCode()),
            default                  => StepDefinition::managerOf((int) $entry['unit']),
        };
    }

    private function topUnit(): int
    {
        return (int) Department::query()->where('level', DepartmentLevel::GeneralAdministration)->value('id');
    }
}
