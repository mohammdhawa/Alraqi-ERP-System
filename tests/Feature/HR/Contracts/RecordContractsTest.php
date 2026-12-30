<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** HR records, corrects and removes contracts (contracts design §4, §8). */
class RecordContractsTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->employee = $this->contracted();
    }

    private function url(int|EmployeeContract|null $contract = null): string
    {
        $id = $contract instanceof EmployeeContract ? $contract->id : $contract;

        return "/api/hr/employees/{$this->employee->id}/contracts".($id === null ? '' : "/{$id}");
    }

    public function test_hr_records_and_renews(): void
    {
        $user = $this->contractsUser();

        $this->postJson($this->url(), ['kind' => 1, 'starts_on' => $this->day(-60), 'ends_on' => $this->day(30), 'note' => 'تجربة'])
            ->assertCreated()
            ->assertJsonPath('message', 'تم تسجيل العقد.')
            ->assertJsonPath('data.kind', ['value' => 1, 'label' => 'قصير'])
            ->assertJsonPath('data.note', 'تجربة')
            ->assertJsonPath('data.in_force', true)
            ->assertJsonPath('data.has_copy', false);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.state', ['value' => 'ending', 'label' => 'ينتهي قريباً']);

        $this->postJson($this->url(), ['kind' => 2, 'starts_on' => $this->day(30), 'ends_on' => $this->day(395)])->assertCreated();

        $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.state.value', 'active')
            ->assertJsonPath('data.lacks_end', false)
            ->assertJsonPath('data.manageable', true)
            ->assertJsonPath('data.kinds.0', ['value' => 1, 'label' => 'قصير', 'ends_on' => 'required', 'proposed_months' => 3])
            ->assertJsonCount(2, 'data.contracts')
            ->assertJsonPath('data.contracts.0.kind.label', 'طويل')
            ->assertJsonPath('data.contracts.0.in_force', false)
            ->assertJsonPath('data.contracts.1.ends_on', $this->day(30))
            ->assertJsonPath('data.contracts.1.counts_until', $this->day(29));
        $this->assertSame([$user->id], $this->employee->contracts()->distinct()->pluck('recorded_by')->all());
    }

    public function test_the_last_day_by_kind(): void
    {
        $this->employee->update(['employment_type' => EmploymentType::Tenured]);
        $this->contractsUser();
        $from = $this->day(-10);

        $refused = [
            ['kind' => 1], ['kind' => 2],
            ['kind' => 4, 'ends_on' => $this->day(10)],
            ['kind' => 1, 'ends_on' => $this->day(-11)],
            ['kind' => 1, 'ends_on' => '10/11/2027'],
        ];
        foreach ($refused as $data) {
            $this->postJson($this->url(), ['starts_on' => $from, ...$data])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        }
        $this->postJson($this->url(), ['kind' => 9, 'starts_on' => $from])->assertUnprocessable()->assertJsonValidationErrors('kind');
        $this->postJson($this->url(), ['kind' => 4])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        $this->postJson($this->url(), ['kind' => 3, 'starts_on' => $this->day(-30), 'ends_on' => $this->day(-20)])->assertCreated();
        $this->postJson($this->url(), ['kind' => 3, 'starts_on' => $from])->assertCreated()
            ->assertJsonPath('data.ends_on', null)->assertJsonPath('data.counts_until', null);
    }

    public function test_a_contracted_employee_needs_a_last_day(): void
    {
        $this->contractsUser();
        $refusal = 'الموظف متعاقد، فلعقده تاريخ نهاية.';

        foreach ([3, 4] as $kind) {
            $this->postJson($this->url(), ['kind' => $kind, 'starts_on' => $this->day(-10)])
                ->assertUnprocessable()->assertJsonPath('errors.ends_on.0', $refusal);
        }

        $dated = $this->contractOf($this->employee, $this->day(-10), $this->day(80));
        $this->patchJson($this->url($dated), ['kind' => 4])->assertUnprocessable()->assertJsonPath('errors.ends_on.0', $refusal);

        // Open before the one that counts: how someone who was مثبت is entered.
        $this->postJson($this->url(), ['kind' => 4, 'starts_on' => $this->day(-900), 'confirm_shortening' => true])->assertCreated();
    }

    public function test_no_two_start_on_one_day(): void
    {
        $this->contractsUser();
        $first = $this->contractOf($this->employee, $this->day(-10), $this->day(80));
        $same = ['kind' => 1, 'starts_on' => $this->day(-10), 'ends_on' => $this->day(90)];

        $this->postJson($this->url(), $same)->assertUnprocessable()
            ->assertJsonPath('errors.starts_on.0', 'لهذا الموظف عقد آخر يبدأ في هذا اليوم.');

        $first->delete();
        $this->postJson($this->url(), $same)->assertCreated();
    }

    public function test_shortening_is_confirmed(): void
    {
        $this->contractOf($this->employee, $this->day(-60), $this->day(100));
        $this->contractsUser();
        $new = ['kind' => 2, 'starts_on' => $this->day(10), 'ends_on' => $this->day(375)];

        $this->postJson($this->url(), $new)->assertUnprocessable()->assertJsonPath('errors.confirm_shortening.0',
            "سينتهي العقد الذي بدأ في {$this->day(-60)} في {$this->day(9)} بدل {$this->day(100)}. أكّد ذلك للمتابعة.");
        $this->postJson($this->url(), [...$new, 'confirm_shortening' => false])->assertUnprocessable();
        $this->assertSame(1, $this->employee->contracts()->count());

        $id = $this->postJson($this->url(), [...$new, 'confirm_shortening' => true])->assertCreated()->json('data.id');
        $this->getJson($this->url())->assertJsonPath('data.contracts.1.counts_until', $this->day(9));

        $this->deleteJson($this->url($id), ['reason' => 'أُدخل بالخطأ'])->assertOk();
        $this->getJson($this->url())->assertJsonPath('data.contracts.0.counts_until', $this->day(100));   // it has its last day back
    }

    public function test_an_open_contract_given_an_end_is_confirmed(): void
    {
        $this->employee->update(['employment_type' => EmploymentType::Tenured]);
        $this->contractOf($this->employee, $this->day(-60), null);
        $this->contractsUser();

        $this->postJson($this->url(), ['kind' => 2, 'starts_on' => $this->day(10), 'ends_on' => $this->day(375)])
            ->assertUnprocessable()->assertJsonPath('errors.confirm_shortening.0',
                "سينتهي العقد الذي بدأ في {$this->day(-60)} في {$this->day(9)} بدل أن يبقى مفتوحاً. أكّد ذلك للمتابعة.");
    }

    public function test_a_correction_keeps_the_rules(): void
    {
        $this->contractsUser();
        $first = $this->contractOf($this->employee, $this->day(-100), $this->day(-10), ['hr_note' => 'أول']);
        $second = $this->contractOf($this->employee, $this->day(-10), $this->day(80));

        $this->patchJson($this->url($first), ['note' => 'ملاحظة'])->assertOk()
            ->assertJsonPath('data.note', 'ملاحظة')
            ->assertJsonPath('data.starts_on', $this->day(-100))
            ->assertJsonPath('data.ends_on', $this->day(-10))
            ->assertJsonPath('data.kind.value', 1);
        $this->patchJson($this->url($first), ['note' => null])->assertOk()->assertJsonPath('data.note', null);

        $this->patchJson($this->url($second), ['starts_on' => $this->day(-100)])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->patchJson($this->url($second), ['starts_on' => $this->day(-40)])->assertUnprocessable()->assertJsonValidationErrors('confirm_shortening');
        $this->patchJson($this->url($second), ['starts_on' => $this->day(-40), 'confirm_shortening' => true])->assertOk();

        // Already confirmed: a later change to something else does not ask again.
        $this->patchJson($this->url($second), ['note' => 'x'])->assertOk();
        // Its own last day, typed shorter, is what was meant.
        $this->patchJson($this->url($second), ['ends_on' => $this->day(40)])->assertOk();
    }

    /** What a kind no longer takes is not asked for again. */
    public function test_a_contract_corrected_to_open_loses_its_last_day(): void
    {
        $this->employee->update(['employment_type' => EmploymentType::Tenured]);
        $this->contractsUser();
        $contract = $this->contractOf($this->employee, $this->day(-10), $this->day(80));

        $this->patchJson($this->url($contract), ['kind' => 4])->assertOk()->assertJsonPath('data.ends_on', null);
    }

    public function test_a_new_last_day_starts_the_reminders_again(): void
    {
        $this->contractsUser();
        $told = array_fill_keys(['hr_60_notified_at', 'notified_30_at', 'ended_notified_at'], now());
        $contract = $this->contractOf($this->employee, $this->day(-100), $this->day(-1), $told);
        $marks = fn (): array => array_filter($contract->fresh()->only(array_keys($told)));

        $this->patchJson($this->url($contract), ['note' => 'x', 'ends_on' => $this->day(-1)])->assertOk();
        $this->assertCount(3, $marks());
        $this->patchJson($this->url($contract), ['ends_on' => $this->day(90)])->assertOk();
        $this->assertSame([], $marks());
    }

    public function test_nobody_writes_their_own(): void
    {
        $contract = $this->contractOf($this->employee, $this->day(-10), $this->day(80));
        $administrator = $this->actingAsAdmin();
        $administrator->update(['employee_id' => $this->employee->id]);
        $holder = fn () => $this->contractsUser(['hr.employees.viewSalary'], employee: $this->employee);

        foreach ([static fn () => null, $holder] as $act) {
            $act();
            $answers = [
                $this->postJson($this->url(), ['kind' => 1, 'starts_on' => $this->day(80), 'ends_on' => $this->day(170)]),
                $this->patchJson($this->url($contract), ['note' => 'x']),
                $this->deleteJson($this->url($contract), ['reason' => 'أُدخل بالخطأ']),
                $this->postJson($this->url($contract).'/copy', ['file' => $this->pdf()]),
            ];
            foreach ($answers as $answer) {
                $answer->assertForbidden()->assertJsonPath('message', 'عقدك يسجّله شخص آخر.');
            }
            $administrator->update(['employee_id' => null]);
        }
        $this->assertSame([[1], []], [$this->employee->contracts()->pluck('kind')->map->value->all(), $this->filesOnDisk()]);
    }

    public function test_own_note_and_opinion_are_hidden(): void
    {
        $said = ['hr_note' => 'سر', 'advice' => RenewalAdvice::DoNotRenew, 'advice_note' => 'سر', 'advised_by' => $this->needless()->id, 'advised_at' => now()];
        $this->contractOf($this->employee, $this->day(-80), $this->day(10), $said);
        $colleague = $this->contracted();
        $this->contractOf($colleague, $this->day(-80), $this->day(10), $said);

        $administrator = $this->actingAsAdmin();
        $administrator->update(['employee_id' => $this->employee->id]);
        $holder = fn () => $this->contractsUser(['hr.employees.viewSalary'], employee: $this->employee);

        foreach ([static fn () => null, $holder] as $act) {
            $act();
            $own = $this->getJson($this->url())->assertOk()->assertJsonPath('data.manageable', false);
            $this->assertStringNotContainsString('سر', json_encode($own->json(), JSON_UNESCAPED_UNICODE));
            $this->assertSame([], array_intersect(['note', 'opinion'], array_keys($own->json('data.contracts.0'))));
            $this->assertArrayNotHasKey('copies', $own->json('data'));

            $this->getJson("/api/hr/employees/{$colleague->id}/contracts")->assertOk()
                ->assertJsonPath('data.contracts.0.note', 'سر')
                ->assertJsonPath('data.contracts.0.opinion.advice', ['value' => 2, 'label' => 'لا أنصح بالتجديد'])
                ->assertJsonPath('data.contracts.0.opinion.note', 'سر');
            $administrator->update(['employee_id' => null]);
        }
    }

    public function test_a_reader_without_the_permission(): void
    {
        $contract = $this->contractOf($this->employee, $this->day(-10), $this->day(80), ['hr_note' => 'سر']);
        $this->actingAsUserWithPermissions(['hr.employees.view']);

        $data = $this->getJson($this->url())->assertOk()->assertJsonPath('data.manageable', false)->json('data');
        $this->assertSame(['id', 'kind', 'starts_on', 'ends_on', 'counts_until', 'in_force', 'recorded_at', 'has_copy'], array_keys($data['contracts'][0]));
        $this->assertArrayNotHasKey('copies', $data);

        $this->postJson($this->url(), ['kind' => 1])->assertForbidden();
        $this->patchJson($this->url($contract), ['note' => 'x'])->assertForbidden();
        $this->deleteJson($this->url($contract), ['reason' => 'أُدخل بالخطأ'])->assertForbidden();
        $this->postJson($this->url($contract).'/copy', [])->assertForbidden();
    }

    public function test_another_divisions_employee_is_refused(): void
    {
        [$unit, , , $inside] = $this->managed();
        $contract = $this->contractOf($this->employee, $this->day(-10), $this->day(80));
        $this->contractsUser([], ScopeType::Unit, $unit->id);

        $this->getJson($this->url())->assertForbidden();
        $this->postJson($this->url(), ['kind' => 1, 'starts_on' => $this->day(80), 'ends_on' => $this->day(170)])->assertForbidden();
        $this->patchJson($this->url($contract), ['note' => 'x'])->assertForbidden();
        $this->deleteJson($this->url($contract), ['reason' => 'أُدخل بالخطأ'])->assertForbidden();
        $this->postJson($this->url($contract).'/copy', ['file' => $this->pdf()])->assertForbidden();

        $this->patchJson("/api/hr/employees/{$inside->id}/contracts/{$contract->id}", ['note' => 'x'])->assertNotFound();
    }

    public function test_nothing_else_moves(): void
    {
        $account = $this->accountOf($this->employee);
        $before = $this->employee->fresh()->only(['status', 'employment_type', 'termination_date', 'hire_date']);
        $this->contractsUser();

        $this->postJson($this->url(), ['kind' => 1, 'starts_on' => $this->day(-200), 'ends_on' => $this->day(-100)])->assertCreated();

        $this->getJson($this->url())->assertJsonPath('data.state.value', 'ended');
        $this->assertEquals($before, $this->employee->fresh()->only(array_keys($before)));
        $this->assertTrue($account->fresh()->is_active);
    }

    public function test_someone_who_left_has_no_state(): void
    {
        $this->contractOf($this->employee, $this->day(-200), $this->day(-100));
        $this->employee->update(['status' => EmployeeStatus::Terminated]);
        $this->contractsUser();

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.state', null)->assertJsonCount(1, 'data.contracts');
    }

    public function test_a_removal_says_why(): void
    {
        $contract = $this->contractOf($this->employee, $this->day(-10), $this->day(80));
        $this->contractsUser();

        $this->deleteJson($this->url($contract))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->deleteJson($this->url($contract), ['reason' => 'أُدخل بالخطأ'])->assertOk()->assertJsonPath('message', 'أُزيل العقد.');

        $this->assertSoftDeleted($contract);
        $this->assertSame('أُدخل بالخطأ', EmployeeContract::withTrashed()->find($contract->id)->removal_reason);
        $this->patchJson($this->url($contract), ['note' => 'x'])->assertNotFound();
    }

    /** The form points out a contract that starts before it. */
    public function test_the_hire_date_comes_with_them(): void
    {
        $this->contractsUser();
        $employee = $this->contracted(['hire_date' => '2024-03-01']);

        $this->getJson("/api/hr/employees/{$employee->id}/contracts")->assertOk()->assertJsonPath('data.hire_date', '2024-03-01');
    }
}
