<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Services\ContractReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A contract ends with its period of work; whoever is back needs a new one (end-of-service design §10). */
class ContractsAfterReturnTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function contracts(): User
    {
        return $this->actingAsScopedUser(['hr.employees.view', 'hr.contracts.manage'], ScopeType::Company, null, Employee::factory()->create(['employment_type' => EmploymentType::Collective])->id);
    }

    /** متعاقد, left a month ago and back ten days since, with a contract of the first period signed past its end. */
    private function returner(int $signedTo = 20, array $with = []): Employee
    {
        $employee = $this->returned($this->day(-30), $this->day(-10), ['employment_type' => EmploymentType::Contracted]);
        EmployeeContract::create(['employee_id' => $employee->id, 'kind' => ContractKind::Short, 'starts_on' => $this->day(-150), 'ends_on' => $this->day($signedTo), ...$with]);

        return $employee;
    }

    public function test_a_returner_needs_a_contract(): void
    {
        $employee = $this->returner(200);
        $this->contracts();

        $this->getJson('/api/hr/contracts?state=missing')->assertOk()->assertJsonPath('data.0.employee.id', $employee->id);
        $this->getJson("/api/hr/employees/{$employee->id}/contracts")->assertOk()
            ->assertJsonPath('data.state.value', ContractState::Missing->value)
            ->assertJsonPath('data.contracts.0.counts_until', $this->day(-30))
            ->assertJsonPath('data.contracts.0.ends_on', $this->day(200))
            ->assertJsonPath('data.contracts.0.in_force', false);

        DB::table('users')->where('employee_id', $employee->id)->update(['is_active' => true]);
        Sanctum::actingAs($employee->user->fresh());
        $this->getJson('/api/me/contracts')->assertOk()
            ->assertJsonPath('data.contracts.0.standing', 'past')->assertJsonPath('data.contracts.0.counts_until', $this->day(-30))
            ->assertJsonPath('data.state.value', ContractState::Missing->value);
    }

    public function test_no_reminder_for_the_old_one(): void
    {
        $unit = $this->unit('إدارة المشاريع');
        $head = $this->leaver(['department_id' => $unit->id, 'employment_type' => EmploymentType::Collective]);
        $unit->update(['manager_id' => $head->id]);
        $employee = $this->returner(20);
        DB::table('employees')->where('id', $employee->id)->update(['department_id' => $unit->id]);
        $this->contracts();

        $this->assertSame([0, 0, 0], array_values(app(ContractReminders::class)->run($this->day())));
        $this->assertSame(0, EmployeeContract::query()->endingWithin(60, $this->day())->count());

        EmployeeContract::create(['employee_id' => $employee->id, 'kind' => ContractKind::Short, 'starts_on' => $this->day(-10), 'ends_on' => $this->day(25)]);
        $this->assertSame([1, 1, 1], array_values(app(ContractReminders::class)->run($this->day())));
        $this->assertSame(1, EmployeeContract::query()->endingWithin(60, $this->day())->count());
    }

    public function test_the_new_one_is_no_renewal(): void
    {
        $employee = $this->returner(20, ['notified_30_at' => now()]);
        $this->contracts();
        $record = fn (array $contract) => $this->postJson("/api/hr/employees/{$employee->id}/contracts", $contract);

        // متعاقد: theirs needs a last day; an open one from the first period may still be entered.
        $record(['kind' => ContractKind::Open->value, 'starts_on' => $this->day(-10)])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $record(['kind' => ContractKind::Short->value, 'starts_on' => $this->day(-10), 'ends_on' => $this->day(100)])->assertCreated();
        $record(['kind' => ContractKind::Open->value, 'starts_on' => $this->day(-100)])->assertUnprocessable()->assertJsonValidationErrors('confirm_shortening');
        $record(['kind' => ContractKind::Short->value, 'starts_on' => $this->day(-300), 'ends_on' => $this->day(-151)])->assertCreated();

        $this->assertSame(0, DB::table('notifications')->where('user_id', $employee->user->id)->count());
        $this->getJson("/api/hr/employees/{$employee->id}/contracts")->assertJsonPath('data.state.value', ContractState::Active->value);
    }

    /** Signed ahead for the days after the last one: what it renewed ended with the first period. */
    public function test_a_renewal_recorded_before_leaving_is_over_too(): void
    {
        $employee = $this->leaver(['employment_type' => EmploymentType::Contracted]);
        $sign = fn (int $from, int $to): EmployeeContract => EmployeeContract::create(['employee_id' => $employee->id, 'kind' => ContractKind::Short, 'starts_on' => $this->day($from), 'ends_on' => $this->day($to)]);
        $sign(-365, -21);
        $renewal = $sign(-20, 20);
        $ahead = $sign(21, 300);
        $this->travel(1)->minutes();
        $this->leftOn($employee, $this->day(-30));
        $this->travel(1)->minutes();
        $this->backOn($employee, $this->day(-5));
        $this->contracts();
        $url = "/api/hr/employees/{$employee->id}/contracts";

        $this->getJson('/api/hr/contracts?state=missing')->assertOk()->assertJsonPath('data.0.employee.id', $employee->id);
        $this->getJson($url)->assertJsonPath('data.state.value', ContractState::Missing->value);
        $this->assertSame(0, EmployeeContract::query()->endingWithin(60, $this->day())->count());

        // The new one stands, whatever was signed for later.
        $id = $this->postJson($url, ['kind' => ContractKind::Short->value, 'starts_on' => $this->day(-5), 'ends_on' => $this->day(30)])->assertCreated()->json('data.id');
        $all = $this->getJson($url)->assertJsonPath('data.state.value', ContractState::Ending->value)->json('data.contracts');
        $this->assertEqualsCanonicalizing(
            [[$id, $this->day(30), true], [$ahead->id, $this->day(-30), false], [$renewal->id, $this->day(-30), false]],
            array_values(array_filter(array_map(static fn (array $one): array => [$one['id'], $one['counts_until'], $one['in_force']], $all), fn (array $one): bool => in_array($one[0], [$id, $ahead->id, $renewal->id], true))),
        );
        $this->assertSame([$id], EmployeeContract::query()->endingWithin(60, $this->day())->pluck('id')->all());
    }

    public function test_the_same_queries_however_many_have_returned(): void
    {
        $this->contracts();
        $this->returner();
        $this->getJson('/api/hr/contracts')->assertOk();   // the permission cache is warm from here
        $counts = [];
        foreach ([1, 8] as $more) {
            foreach (range(1, $more) as $ignored) {
                $this->returner();
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/hr/contracts')->assertOk();
            $counts[] = count(DB::getQueryLog());
        }

        $this->assertSame($counts[0], $counts[1]);
    }
}
