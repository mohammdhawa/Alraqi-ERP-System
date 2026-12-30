<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Who needs a decision on their contract (contracts design §5, §10.1). */
class ContractStatusTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    private const URL = '/api/hr/contracts';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /** @return list<int> the employees listed, in order */
    private function listed(string $query = ''): array
    {
        return array_column(array_column($this->getJson(self::URL.$query)->assertOk()->json('data'), 'employee'), 'id');
    }

    /** An employee whose last contract ends this many days from today. */
    private function ending(int $days, array $with = [], array $contract = []): Employee
    {
        $employee = $this->contracted($with);
        $this->contractOf($employee, $this->day($days - 90), $this->day($days), $contract);

        return $employee;
    }

    public function test_the_counts_and_the_states(): void
    {
        $active = $this->ending(80, ['first_name' => 'ب']);
        $soon = $this->ending(20);
        $ended = $this->ending(-5);
        $missing = $this->contracted(['first_name' => 'أ']);
        $upcoming = $this->contracted(['first_name' => 'ج']);
        $this->contractOf($upcoming, $this->day(5), $this->day(95));
        $this->needless();
        $this->contractsUser();

        $counts = ['ending' => 1, 'ended' => 1, 'missing' => 1, 'upcoming' => 1, 'active' => 1, 'all' => 5];
        $this->getJson(self::URL)->assertOk()->assertJsonPath('counts', $counts)->assertJsonPath('meta.total', 5)
            ->assertJsonPath('data.0.state', ['value' => 'ended', 'label' => 'عقده منتهٍ'])
            ->assertJsonPath('data.0.days_left', -5)
            ->assertJsonPath('data.1.days_left', 20)
            ->assertJsonPath('data.1.contract.ends_on', $this->day(20))
            ->assertJsonPath('data.1.employee.employment_type', ['value' => 1, 'label' => 'متعاقد'])
            ->assertJsonPath('data.2.contract', null)
            ->assertJsonPath('data.2.days_left', null);
        // What needs a decision first, by last day; the rest by name.
        $this->assertSame([$ended->id, $soon->id, $missing->id, $active->id, $upcoming->id], $this->listed());

        $this->getJson(self::URL.'?state=ending')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('counts', $counts);
        $this->assertSame([$soon->id], $this->listed('?state=ending'));
        $this->assertSame([$missing->id], $this->listed('?state=missing'));
        $this->getJson(self::URL.'?state=x')->assertUnprocessable()->assertJsonValidationErrors('state');
    }

    public function test_leavers_are_absent_and_the_suspended_present(): void
    {
        $this->ending(10, ['status' => EmployeeStatus::Terminated]);
        $suspended = $this->ending(10, ['status' => EmployeeStatus::Suspended]);
        $this->contractsUser();

        $this->assertSame([$suspended->id], $this->listed());
    }

    public function test_someone_made_contracted_on_an_open_contract(): void
    {
        $employee = $this->contracted(['employment_type' => EmploymentType::Tenured]);
        $this->contractOf($employee, $this->day(-500), null);
        $this->contractsUser();
        $this->getJson(self::URL)->assertJsonPath('data.0.state.value', 'active')->assertJsonPath('data.0.lacks_end', false);

        $employee->update(['employment_type' => EmploymentType::Contracted]);

        $this->getJson(self::URL)->assertJsonPath('data.0.state.value', 'missing')->assertJsonPath('data.0.lacks_end', true)
            ->assertJsonPath('data.0.contract.kind.value', 4)->assertJsonPath('data.0.days_left', null);
    }

    public function test_the_filters(): void
    {
        [$unit] = $this->managed();
        $section = Department::create(['name' => 'قسم', 'level' => 3, 'parent_id' => $unit->id]);
        $paper = fn (Employee $employee): int => $this->paper($employee, EmployeeDocumentType::Contract)->id;
        $first = $this->ending(10, ['first_name' => 'نزار', 'department_id' => $section->id]);
        $second = $this->ending(20, ['employee_number' => '7788'], ['kind' => ContractKind::Long]);
        $second->contracts()->sole()->update(['employee_document_id' => $paper($second)]);
        $gone = $this->ending(30);
        $gone->contracts()->sole()->update(['employee_document_id' => $paper($gone)]);
        $gone->documents()->sole()->delete();
        $this->contractsUser();

        $this->assertContains($first->id, $this->listed("?department_id={$unit->id}"));
        $this->assertNotContains($second->id, $this->listed("?department_id={$unit->id}"));
        $this->assertSame([$second->id], $this->listed('?kind=2'));
        $this->assertSame([$first->id, $gone->id], $this->listed('?without_copy=1'));
        $this->assertSame([$first->id], $this->listed('?search='.urlencode('نزار')));
        $this->assertSame([$second->id], $this->listed('?search=7788'));
        $this->getJson(self::URL.'?search=7788')->assertJsonPath('counts.all', 1);
    }

    /** The one that counts is the last: an older kind is not what they are on. */
    public function test_a_row_is_the_last_contract(): void
    {
        $employee = $this->ending(-10);
        $renewal = $this->contractOf($employee, $this->day(-10), $this->day(300), ['kind' => ContractKind::Long]);
        $this->contractsUser();

        $this->getJson(self::URL)->assertJsonCount(1, 'data')->assertJsonPath('data.0.contract.id', $renewal->id);
        $this->assertSame([], $this->listed('?kind=1'));
    }

    public function test_the_list_keeps_to_the_scope(): void
    {
        [$unit, , , $inside] = $this->managed();
        $this->ending(10);
        $this->contractsUser([], ScopeType::Unit, $unit->id);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('counts.all', 1)->assertJsonPath('data.0.employee.id', $inside->id);

        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_own_row_hides_the_opinion(): void
    {
        $said = ['hr_note' => 'سر', 'advice' => RenewalAdvice::DoNotRenew, 'advice_note' => 'سر', 'advised_at' => now()];
        $own = $this->ending(10, contract: $said);
        $colleague = $this->ending(20, contract: $said);
        $this->contractsUser(employee: $own);

        [$mine, $theirs] = $this->getJson(self::URL)->assertOk()->json('data');

        $this->assertSame([$own->id, $colleague->id], [$mine['employee']['id'], $theirs['employee']['id']]);
        $this->assertSame([], array_intersect(['note', 'opinion'], array_keys($mine['contract'])));
        $this->assertSame(['سر', 'سر', 2], [$theirs['contract']['note'], $theirs['contract']['opinion']['note'], $theirs['contract']['opinion']['advice']['value']]);
    }

    public function test_the_manager_is_named(): void
    {
        [$unit, $head, , $employee] = $this->managed();
        $root = Department::find($unit->parent_id);
        $general = $this->contracted(['department_id' => $root->id]);
        $root->update(['manager_id' => $general->id]);
        $head->update(['employment_type' => EmploymentType::Contracted]);
        $this->contractsUser();

        $managers = array_column($this->getJson(self::URL)->assertOk()->json('data'), 'manager', null);
        $rows = array_combine($this->listed(), array_map(static fn (?array $manager): ?int => $manager['id'] ?? null, $managers));

        $this->assertSame([$head->id, $general->id, null], [$rows[$employee->id], $rows[$head->id], $rows[$general->id]]);
    }

    public function test_the_query_count_is_fixed(): void
    {
        [$unit] = $this->managed();
        $this->contractsUser(['hr.employees.viewSalary']);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::URL.'?per_page=50')->assertOk();

            return count(DB::getQueryLog());
        };
        $add = function (int $how) use ($unit): void {
            foreach (range(1, $how) as $n) {
                $employee = $this->ending($n, ['department_id' => $unit->id]);
                $employee->contracts()->sole()->update([
                    'employee_document_id' => $this->paper($employee, EmployeeDocumentType::Contract)->id,
                    'advice' => RenewalAdvice::Renew, 'advised_by' => $employee->id,
                ]);
            }
        };

        $add(3);
        $this->getJson(self::URL);   // the first request of a user warms the permission cache
        $three = $count();
        $add(17);

        $this->assertSame($three, $count());
    }

    /** For its filter: the clients keep no list of the kinds. */
    public function test_the_page_serves_the_kinds(): void
    {
        $this->contractsUser();

        $this->getJson(self::URL)->assertOk()->assertJsonCount(4, 'kinds')
            ->assertJsonPath('kinds.0', ['value' => 1, 'label' => 'قصير', 'ends_on' => 'required', 'proposed_months' => 3]);
    }
}
