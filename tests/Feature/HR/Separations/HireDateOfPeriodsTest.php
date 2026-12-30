<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\HR\Enums\AssignmentReason;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Exceptions\AssignmentConflictException;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The hire date is the present period's, and so is the posting that follows it (end-of-service design §10). */
class HireDateOfPeriodsTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private function hired(Employee $employee, ?string $on): TestResponse
    {
        return $this->putJson("/api/hr/employees/{$employee->id}", ['hire_date' => $on]);
    }

    /** @return list<array{0: string, 1: ?string}> */
    private function postings(Employee $employee): array
    {
        return $employee->assignments()->reorder()->orderBy('from_date')->orderBy('id')->get()
            ->map(static fn ($one): array => [$one->from_date->toDateString(), $one->to_date?->toDateString()])->all();
    }

    public function test_correcting_the_return_date(): void
    {
        $employee = $this->returned('2026-03-31', '2026-05-10');
        $this->actingAsAdmin();

        foreach (['2026-05-20', '2026-04-01'] as $day) {
            $this->hired($employee, $day)->assertOk();
            $this->assertSame([['2020-01-01', '2026-03-31'], [$day, null]], $this->postings($employee));
        }
        $record = $employee->separations()->sole();
        $this->assertSame(['2020-01-01', '2026-03-31'], [$record->starts_on->toDateString(), $record->last_day->toDateString()]);
    }

    public function test_the_return_date_stays_after_the_first_period(): void
    {
        $employee = $this->returned('2026-03-31', '2026-05-10');
        $this->actingAsAdmin();
        $after = 'تاريخ التعيين يجب أن يكون بعد آخر يوم من فترة العمل السابقة (2026-03-31).';

        $this->hired($employee, '2026-03-31')->assertUnprocessable()->assertJsonValidationErrors(['hire_date' => $after]);
        $this->hired($employee, '2019-01-01')->assertUnprocessable()->assertJsonValidationErrors(['hire_date' => $after]);
        $this->hired($employee, null)->assertUnprocessable()->assertJsonValidationErrors(['hire_date' => 'تاريخ العودة إلى العمل مطلوب.']);

        foreach (['2026-03-31', null] as $day) {
            try {
                $employee->fresh()->update(['hire_date' => $day]);
                $this->fail('refused beneath every writer');
            } catch (AssignmentConflictException) {
            }
        }
        $this->assertSame('2026-05-10', $employee->fresh()->hire_date->toDateString());
        $this->assertSame([['2020-01-01', '2026-03-31'], ['2026-05-10', null]], $this->postings($employee));
    }

    /** Someone who never left may still have no hire date. */
    public function test_a_first_hire_date_may_be_emptied(): void
    {
        $employee = $this->leaver();
        $this->actingAsAdmin();

        $this->hired($employee, null)->assertOk();
        $this->assertNull($employee->fresh()->hire_date);
    }

    public function test_back_in_the_same_unit_opens_a_posting(): void
    {
        $employee = $this->leaver();
        $this->leftOn($employee, '2026-03-31');

        $employee->update(['status' => EmployeeStatus::Active, 'hire_date' => '2026-05-10', 'termination_date' => null]);

        $this->assertSame([['2020-01-01', '2026-03-31'], ['2026-05-10', null]], $this->postings($employee));
        $posting = $employee->currentAssignment()->sole();
        $this->assertSame([AssignmentReason::Hire, $employee->department_id], [$posting->reason, $posting->department_id]);
    }

    /** Whoever was set back by hand before this kept their posting open: nothing is added. */
    public function test_back_with_a_posting_still_open(): void
    {
        $employee = $this->leaver();
        $employee->update(['status' => EmployeeStatus::Terminated]);
        $employee->update(['status' => EmployeeStatus::Active]);

        $this->assertSame([['2020-01-01', null]], $this->postings($employee));
    }

    public function test_correcting_the_hire_date_of_someone_who_left(): void
    {
        $employee = $this->leaver();
        $record = $this->leftOn($employee, '2026-03-31');
        $this->hr(['hr.employees.update']);

        $this->hired($employee, '2026-04-01')->assertUnprocessable();
        $this->hired($employee, '2019-06-01')->assertOk();
        $this->assertSame('2019-06-01', $record->fresh()->starts_on->toDateString());
        $this->assertSame([['2019-06-01', '2026-03-31']], $this->postings($employee));

        $this->patchJson("/api/hr/separations/{$record->id}", ['last_day' => '2019-09-01'])->assertOk();
        $this->assertSame([['2019-06-01', '2019-09-01']], $this->postings($employee));
    }

    /** The second time, only the second record begins then. */
    public function test_correcting_it_after_leaving_twice(): void
    {
        $employee = $this->returned('2026-03-31', '2026-05-10');
        $second = $this->leftOn($employee, '2026-08-31');
        $this->actingAsAdmin();

        $this->hired($employee, '2026-03-20')->assertUnprocessable()->assertJsonValidationErrors('hire_date');
        $this->hired($employee, '2026-05-01')->assertOk();

        $this->assertSame(['2020-01-01', '2026-05-01'], $employee->pastPeriods()->get()->map(static fn ($one): string => $one->starts_on->toDateString())->all());
        $this->assertSame('2026-05-01', $second->fresh()->starts_on->toDateString());
        $this->assertSame([['2020-01-01', '2026-03-31'], ['2026-05-01', '2026-08-31']], $this->postings($employee));
    }

    public function test_the_second_ending_starts_at_the_return(): void
    {
        $employee = $this->returned($this->day(-60), $this->day(-30));
        $record = $this->separationOf($employee, $this->day(-1));
        $this->artisan('hr:separations-close');

        $this->assertSame($this->day(-30), $record->refresh()->starts_on->toDateString());
        $this->assertSame([['2020-01-01', $this->day(-60)], [$this->day(-30), $this->day(-1)]], $this->postings($employee));
    }
}
