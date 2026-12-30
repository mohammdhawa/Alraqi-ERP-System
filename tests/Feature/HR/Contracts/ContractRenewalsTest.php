<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The direct manager's opinion on a renewal (contracts design §7). */
class ContractRenewalsTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    private const URL = '/api/me/contract-renewals';

    private Department $unit;

    private Employee $head;

    private User $account;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        [$this->unit, $this->head, $this->account, $this->employee] = $this->managed();
        Sanctum::actingAs($this->account);
    }

    private function ending(int $days, ?Employee $employee = null, array $with = []): EmployeeContract
    {
        return $this->contractOf($employee ?? $this->employee, $this->day($days - 90), $this->day($days), $with);
    }

    private function inUnit(array $with = []): Employee
    {
        return $this->contracted(['department_id' => $this->unit->id, ...$with]);
    }

    /** @return list<int> */
    private function listed(): array
    {
        return array_column($this->getJson(self::URL)->assertOk()->json('data'), 'id');
    }

    private function waiting(): int
    {
        return $this->getJson('/api/me/summary')->assertOk()->json('data.contract_renewals.waiting_count');
    }

    public function test_the_opinion_follows_todays_manager(): void
    {
        $contract = $this->ending(30);
        $url = self::URL."/{$contract->id}";

        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.days_left', 30)->assertJsonPath('data.0.opinion', null);
        $this->putJson($url, ['advice' => 2])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->putJson($url, ['advice' => 3])->assertUnprocessable()->assertJsonValidationErrors('advice');
        $this->putJson($url, ['advice' => 1])->assertOk()->assertJsonPath('message', 'تم حفظ رأيك.')
            ->assertJsonPath('data.opinion.advice', ['value' => 1, 'label' => 'أنصح بالتجديد']);

        $new = $this->accountOf($this->needless());
        $this->unit->update(['manager_id' => $new->employee_id]);

        $this->putJson($url, ['advice' => 1])->assertNotFound();
        $this->assertSame([], $this->listed());

        Sanctum::actingAs($new);
        $this->getJson(self::URL)->assertJsonPath('data.0.opinion.advice.value', 1)->assertJsonPath('data.0.opinion.by.id', $this->head->id);
        $this->putJson($url, ['advice' => 2, 'note' => 'لا حاجة للوظيفة'])->assertOk();

        $saved = $contract->fresh();
        $this->assertSame([RenewalAdvice::DoNotRenew, 'لا حاجة للوظيفة', $new->employee_id], [$saved->advice, $saved->advice_note, (int) $saved->advised_by]);
        $this->assertNotNull($saved->advised_at);
    }

    public function test_a_move_to_another_unit_hands_it_over(): void
    {
        $contract = $this->ending(30);
        [$other, , $new] = $this->managed();
        $this->employee->update(['department_id' => $other->id]);

        Sanctum::actingAs($this->account);
        $this->assertSame([], $this->listed());
        $this->putJson(self::URL."/{$contract->id}", ['advice' => 1])->assertNotFound();

        Sanctum::actingAs($new);
        $this->assertSame([$contract->id], $this->listed());
        $this->putJson(self::URL."/{$contract->id}", ['advice' => 1])->assertOk();
    }

    /** A reason is asked of «لا أنصح» alone, so the names of what changed would tell the employee which it was. */
    public function test_the_audit_list_does_not_tell_which_answer(): void
    {
        $fields = [];

        foreach ([['advice' => 1], ['advice' => 2, 'note' => 'سبب']] as $answer) {
            $employee = $this->inUnit();
            $contract = $this->ending(10, $employee);
            Sanctum::actingAs($this->account);
            $this->putJson(self::URL."/{$contract->id}", $answer)->assertOk();

            $this->actingAsScopedUser(['auth.audit.view'], ScopeType::Company, null, $employee->id);
            $changed = $this->getJson("/api/auth/audit-logs?auditable_type=employee_contract&auditable_id={$contract->id}&event=updated")
                ->assertOk()->assertJsonCount(1, 'data')->json('data.0.changed_fields');
            sort($changed);   // MySQL keeps JSON keys in an order of its own
            $fields[] = $changed;
        }

        $this->assertSame([['advised_at', 'advised_by'], ['advised_at', 'advised_by']], $fields);
    }

    public function test_what_is_open_for_an_opinion(): void
    {
        $this->ending(31);
        $soon = $this->ending(30, $this->inUnit());
        $ended = $this->ending(-10, $this->inUnit());
        $renewed = $this->inUnit();
        $this->ending(5, $renewed);
        $this->contractOf($renewed, $this->day(5), $this->day(95));
        $this->ending(5, $this->inUnit(['status' => EmployeeStatus::Terminated]));
        $this->contractOf($this->inUnit(), $this->day(-300), null);
        $this->ending(5, $this->contracted());   // another unit's

        $this->assertSame([$ended->id, $soon->id], $this->listed());
    }

    public function test_a_contract_not_open_is_not_found(): void
    {
        $removed = $this->ending(5, $this->inUnit());
        $removed->delete();
        $ids = [$this->ending(31)->id, $this->ending(5, $this->contracted())->id, $this->ending(5, $this->inUnit(['status' => EmployeeStatus::Terminated]))->id, $removed->id, 999999];

        foreach ($ids as $id) {
            $this->putJson(self::URL."/{$id}", ['advice' => 1])->assertNotFound();
        }
        $this->assertSame(0, EmployeeContract::withTrashed()->whereNotNull('advice')->count());
    }

    public function test_no_opinion_after_a_renewal(): void
    {
        $contract = $this->ending(5, with: ['advice' => RenewalAdvice::Renew]);
        $this->contractOf($this->employee, $this->day(5), $this->day(95));

        $this->putJson(self::URL."/{$contract->id}", ['advice' => 2, 'note' => 'لا'])->assertConflict()->assertJsonPath('message', 'جُدّد هذا العقد.');

        $this->assertSame(RenewalAdvice::Renew, $contract->fresh()->advice);
    }

    public function test_what_the_manager_reads(): void
    {
        $paper = $this->paper($this->employee, EmployeeDocumentType::Contract);
        $contract = $this->ending(5, with: ['hr_note' => 'سر', 'employee_document_id' => $paper->id]);

        $rows = $this->getJson(self::URL)->assertOk()->json('data');

        $this->assertSame(['id', 'employee', 'kind', 'starts_on', 'ends_on', 'days_left', 'opinion'], array_keys($rows[0]));
        $this->assertSame(['id', 'full_name', 'employee_number', 'department', 'job_title'], array_keys($rows[0]['employee']));
        $answer = $this->putJson(self::URL."/{$contract->id}", ['advice' => 1])->assertOk()->json('data');
        $this->assertSame(array_keys($rows[0]), array_keys($answer));
    }

    public function test_a_unit_head_is_asked_about_by_the_one_above(): void
    {
        $general = $this->accountOf($this->needless());
        Department::find($this->unit->parent_id)->update(['manager_id' => $general->employee_id]);
        $own = $this->ending(5, $this->head);

        $this->assertSame([], $this->listed());
        $this->putJson(self::URL."/{$own->id}", ['advice' => 1])->assertNotFound();

        Sanctum::actingAs($general);
        $this->assertSame([$own->id], $this->listed());
    }

    /** The unit was closed; its people are still the division's. */
    public function test_a_closed_unit_does_not_hide_its_people(): void
    {
        $section = Department::create(['name' => 'قسم', 'level' => 3, 'parent_id' => $this->unit->id]);
        $contract = $this->ending(5, $this->contracted(['department_id' => $section->id]));
        $section->delete();

        $this->assertSame([$contract->id], $this->listed());
    }

    /** The home is their only way to it: the reminder went to the manager before. */
    public function test_one_the_manager_before_answered_waits_for_the_new_one(): void
    {
        $contract = $this->ending(5);
        $this->putJson(self::URL."/{$contract->id}", ['advice' => 2, 'note' => 'كثير الغياب'])->assertOk();
        $this->assertSame(0, $this->waiting());

        $new = $this->accountOf($this->needless());
        $this->unit->update(['manager_id' => $new->employee_id]);
        $this->assertSame(0, $this->waiting());

        Sanctum::actingAs($new);
        $this->assertSame(1, $this->waiting());
        $this->assertSame(RenewalAdvice::DoNotRenew, $contract->fresh()->advice);

        $this->putJson(self::URL."/{$contract->id}", ['advice' => 1])->assertOk();
        $this->assertSame(0, $this->waiting());
    }

    public function test_the_summary_counts_what_waits(): void
    {
        $contract = $this->ending(5);
        $this->assertSame(1, $this->waiting());

        $this->putJson(self::URL."/{$contract->id}", ['advice' => 1])->assertOk();
        $this->assertSame(0, $this->waiting());

        $contract->update(['advice' => null]);
        Sanctum::actingAs($this->accountOf($this->employee));
        $this->assertSame(0, $this->waiting());
    }
}
