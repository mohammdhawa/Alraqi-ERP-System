<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** PATCH on a record: the unit until it is closed, what was said of it afterwards (end-of-service design §4.2, §5). */
class CorrectSeparationTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function amend(EmployeeSeparation $record, array $sent): TestResponse
    {
        return $this->patchJson("/api/hr/separations/{$record->id}", $sent);
    }

    private function closed(Employee $employee, int $lastDay = -5): EmployeeSeparation
    {
        $record = $this->separationOf($employee, $this->day($lastDay));
        $this->artisan('hr:separations-close');

        return $record->refresh();
    }

    public function test_the_unit_may_change_until_closing(): void
    {
        $this->gm();
        $unit = $this->unit('إدارة المشاريع');
        $head = $this->leaver(['department_id' => $unit->id]);
        $unit->update(['manager_id' => $head->id]);
        $this->hr();
        $this->postJson("/api/hr/employees/{$head->id}/separations", ['reason' => 1, 'last_day' => $this->day(5), 'leave_vacant' => true])->assertCreated();
        $record = EmployeeSeparation::sole();
        $next = $this->leaver();

        $this->amend($record, ['next_manager_id' => $next->id])->assertOk()->assertJsonPath('data.unit.next_manager.id', $next->id);
        $this->assertSame([$next->id, false, 1], [$record->fresh()->next_manager_id, $record->fresh()->leave_vacant, Approval::query()->count()]);

        $record->update(['status' => SeparationStatus::Approved]);
        $this->amend($record, ['leave_vacant' => true])->assertOk();
        $this->assertSame([null, true], [$record->fresh()->next_manager_id, $record->fresh()->leave_vacant]);

        $this->amend($record, ['next_manager_id' => $head->id])->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        $this->amend($record, [])->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        $this->amend($record, ['leave_vacant' => true, 'last_day' => $this->day(9)])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->amend($record, ['leave_vacant' => true, 'reason' => 2])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $record->update(['status' => SeparationStatus::Closed]);
        $this->amend($record, ['next_manager_id' => $next->id])->assertUnprocessable()->assertJsonValidationErrors('next_manager_id');
        foreach ([SeparationStatus::Rejected, SeparationStatus::Cancelled] as $status) {
            $record->update(['status' => $status]);
            $this->amend($record, ['leave_vacant' => true])->assertConflict();
        }
    }

    public function test_a_correction(): void
    {
        $employee = $this->leaver();
        $record = $this->closed($employee);
        $closedAt = $record->closed_at;
        $this->hr();

        $this->amend($record, ['last_day' => $this->day(-9), 'reason' => 4, 'company' => 'أصل'])->assertOk()
            ->assertJsonPath('message', 'حُفظ التصحيح.')->assertJsonPath('data.last_day', $this->day(-9));

        $record->refresh();
        $this->assertSame([SeparationReason::Transfer, 'أصل', $this->day(-9), SeparationStatus::Closed], [$record->reason, $record->company, $record->last_day->toDateString(), $record->status]);
        $this->assertTrue($record->closed_at->equalTo($closedAt));
        $this->assertSame($this->day(-9), $employee->fresh()->termination_date->toDateString());
        $this->assertSame($this->day(-9), $employee->assignments()->sole()->to_date->toDateString());
        $this->assertSame([EmployeeStatus::Terminated, false, 0], [$employee->fresh()->status, $employee->user->fresh()->is_active, Approval::query()->count()]);

        $audit = DB::table('audit_logs')->where('auditable_type', 'employee_separation')->where('event', 'updated')->orderByDesc('id')->first();
        $old = Carbon::parse(json_decode($audit->old_values, true)['last_day'])->setTimezone(config('app.timezone'));   // stored in UTC, as every date the log keeps
        $this->assertSame($this->day(-5), $old->toDateString());
        $this->assertStringContainsString($this->day(-9), $audit->new_values);

        // What is not sent stays; a reason that asks for no company drops it.
        $this->amend($record, ['note' => 'سلّم سيارته'])->assertOk()->assertJsonPath('data.company', 'أصل');
        $this->amend($record, ['reason' => 1])->assertOk()->assertJsonPath('data.company', null)->assertJsonPath('data.note', 'سلّم سيارته');
    }

    /** Each record and posting is of its own period (return-to-work plan R9). */
    public function test_correcting_the_first_of_two(): void
    {
        $employee = $this->returned($this->day(-90), $this->day(-60));
        $second = $this->leftOn($employee, $this->day(-10));
        [$first] = $employee->pastPeriods()->get()->all();
        $postings = static fn (): array => $employee->assignments()->reorder()->orderBy('from_date')->get()->map(static fn ($one): array => [$one->from_date->toDateString(), $one->to_date?->toDateString()])->all();
        $this->hr();

        $this->amend($first, ['last_day' => $this->day(-100)])->assertOk();
        $this->assertSame([['2020-01-01', $this->day(-100)], [$this->day(-60), $this->day(-10)]], $postings());
        $this->assertSame([$this->day(-10), $this->day(-10)], [$employee->fresh()->termination_date->toDateString(), $second->fresh()->last_day->toDateString()]);

        $this->amend($first, ['last_day' => $this->day(-60)])->assertUnprocessable()
            ->assertJsonValidationErrors(['last_day' => "آخر يوم عمل يجب أن يسبق العودة إلى العمل ({$this->day(-60)})."]);
        $this->amend($first, ['last_day' => $this->day(-61)])->assertOk();

        $this->amend($second, ['last_day' => $this->day(-61)])->assertUnprocessable();
        $this->amend($second, ['last_day' => $this->day(-20)])->assertOk();
        $this->assertSame([['2020-01-01', $this->day(-61)], [$this->day(-60), $this->day(-20)]], $postings());
        $this->assertSame($this->day(-20), $employee->fresh()->termination_date->toDateString());
    }

    public function test_correcting_after_a_return(): void
    {
        $employee = $this->returned($this->day(-90), $this->day(-60));
        $record = $employee->pastPeriods()->sole();
        $this->hr();

        $this->amend($record, ['last_day' => $this->day(-59)])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->amend($record, ['last_day' => $this->day(-80), 'reason' => 5])->assertOk()->assertJsonPath('data.returned_on', $this->day(-60));

        $employee->refresh();
        $this->assertSame([EmployeeStatus::Active, null, $this->day(-60)], [$employee->status, $employee->termination_date, $employee->hire_date->toDateString()]);
        $this->assertSame($this->day(-80), $employee->assignments()->reorder()->orderBy('from_date')->first()->to_date->toDateString());
        $this->assertNull($employee->currentAssignment()->sole()->to_date);
    }

    public function test_what_a_correction_may_not_say(): void
    {
        $record = $this->closed($this->leaver());
        $this->hr();

        $this->amend($record, ['last_day' => '2019-12-31'])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->amend($record, ['last_day' => $this->day(1)])->assertUnprocessable()
            ->assertJsonValidationErrors(['last_day' => 'انتهت الخدمة، فلا يكون آخر يوم عمل في المستقبل.']);
        $this->amend($record, ['last_day' => null])->assertUnprocessable()->assertJsonValidationErrors('last_day');
        $this->amend($record, ['reason' => 4])->assertUnprocessable()->assertJsonValidationErrors('company');
        $this->amend($record, ['status' => 5])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'لا يُعدَّل هذا الحقل هنا.']);
        $this->assertSame($this->day(-5), $record->fresh()->last_day->toDateString());

        $this->hr([], ScopeType::Unit, $this->leaver()->department_id);
        $this->amend($record, ['note' => 'لا'])->assertForbidden();
    }

    /** Only the posting this ending closed: an earlier one ended for its own reason. */
    public function test_the_posting_it_did_not_end_stays(): void
    {
        $employee = $this->leaver();
        $record = $this->closed($employee);
        $employee->assignments()->sole()->update(['to_date' => $this->day(-30)]);
        $this->hr();

        $this->amend($record, ['last_day' => $this->day(-9)])->assertOk();

        $this->assertSame($this->day(-30), $employee->assignments()->sole()->to_date->toDateString());
    }

    /** Two at once: what one did not send stays as the other has just saved it. */
    public function test_a_correction_leaves_alone_what_another_has_just_saved(): void
    {
        $employee = $this->leaver();
        $record = $this->closed($employee);
        $this->hr();
        $saved = false;
        Event::listen(function (TransactionBeginning $event) use ($record, &$saved): void {
            if (! $saved) {
                $saved = true;
                DB::table('employee_separations')->where('id', $record->id)->update(['last_day' => $this->day(-12)]);
                DB::table('employees')->where('id', $record->employee_id)->update(['termination_date' => $this->day(-12)]);
            }
        });

        $this->amend($record, ['note' => 'سلّم سيارته'])->assertOk();

        $this->assertTrue($saved);
        $this->assertSame([$this->day(-12), 'سلّم سيارته'], [$record->fresh()->last_day->toDateString(), $record->fresh()->note]);
        $this->assertSame($this->day(-12), $employee->fresh()->termination_date->toDateString());
    }
}
