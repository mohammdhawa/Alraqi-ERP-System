<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The contracts' table, its trail and its permission (contracts design §8, §9). */
class ContractTablesTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_a_contract_is_as_it_was_signed(): void
    {
        $contract = $this->contractOf($employee = $this->contracted(), '2027-01-01', '2027-04-01')->fresh();

        $this->assertSame([ContractKind::Short, '2027-01-01', '2027-04-01'], [$contract->kind, $contract->starts_on->toDateString(), $contract->ends_on->toDateString()]);
        $this->assertSame([$contract->id], $employee->contracts()->pluck('id')->all());
    }

    /** Somebody in HR could otherwise read there what their manager said of them. */
    public function test_the_trail_never_holds_the_opinion(): void
    {
        $contract = $this->contractOf($this->contracted(), $this->day(-300), $this->day(20), ['hr_note' => 'سر أول']);
        $contract->update(['advice' => RenewalAdvice::DoNotRenew, 'advice_note' => 'سر ثانٍ']);
        $contract->delete();

        [$created, $updated, $deleted] = DB::table('audit_logs')->where('auditable_type', 'employee_contract')->orderBy('id')->get()->all();

        $new = json_decode($created->new_values, true);
        $this->assertSame(['***REDACTED***', $this->day(-300)], [$new['hr_note'], substr($new['starts_on'], 0, 10)]);
        $changed = json_decode($updated->new_values, true);
        $this->assertSame([], $changed);   // not even their names: a reason is asked of one answer only
        $old = json_decode($deleted->old_values, true);
        $this->assertSame('***REDACTED***', $old['hr_note']);
        $this->assertArrayNotHasKey('advice', $old);
        $this->assertArrayNotHasKey('advice_note', $old);
    }

    public function test_a_removed_paper_is_no_copy(): void
    {
        $employee = $this->contracted();
        $paper = $this->paper($employee, EmployeeDocumentType::Contract);
        $contract = $this->contractOf($employee, $this->day(-10), $this->day(300), ['employee_document_id' => $paper->id]);

        $this->assertSame($paper->id, $contract->fresh()->copy->id);
        $paper->delete();
        $this->assertNull($contract->fresh()->copy);
    }

    public function test_the_permission_keeps_to_its_unit(): void
    {
        [$unit, , , $inside] = $this->managed();
        $user = $this->contractsUser([], ScopeType::Unit, $unit->id);

        $this->assertTrue(Gate::forUser($user)->allows('manageContracts', $inside));
        $this->assertFalse(Gate::forUser($user)->allows('manageContracts', Employee::factory()->create()));
    }
}
