<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Services\ContractReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Nobody is asked about renewing someone who leaves (end-of-service design §6). */
class ContractsOfLeaversTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    public function test_no_reminder_once_approved(): void
    {
        $unit = $this->unit('إدارة المشاريع');
        $head = $this->leaver(['department_id' => $unit->id, 'employment_type' => EmploymentType::Collective]);
        $unit->update(['manager_id' => $head->id]);
        $employee = $this->leaver(['department_id' => $unit->id, 'employment_type' => EmploymentType::Contracted]);
        $contract = EmployeeContract::create(['employee_id' => $employee->id, 'kind' => ContractKind::Short, 'starts_on' => $this->day(-150), 'ends_on' => $this->day(30)]);
        $this->actingAsScopedUser(['hr.employees.view', 'hr.contracts.manage'], ScopeType::Company, null, Employee::factory()->create(['employment_type' => EmploymentType::Collective])->id);
        $record = $this->separationOf($employee, $this->day(20));

        $morning = function () use ($contract): array {
            DB::table('employee_contracts')->where('id', $contract->id)->update(['notified_30_at' => null, 'hr_60_notified_at' => null]);

            return array_values(app(ContractReminders::class)->run($this->day()));
        };
        $asked = fn (): int => EmployeeContract::query()->endingWithin(30, $this->day())->count();

        $this->assertSame([[0, 0, 0], 0], [$morning(), $asked()]);

        foreach ([SeparationStatus::Pending, SeparationStatus::Cancelled] as $status) {
            $record->update(['status' => $status]);
            $this->assertSame([[1, 1, 1], 1], [$morning(), $asked()], $status->label());
        }
    }
}
