<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\JobTitle;
use App\Modules\Performance\Services\CyclePeople;
use App\Modules\Performance\Support\CyclePerson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** Who a cycle evaluates, in which unit and by whom (evaluation design §7.1; plan F6, F7). */
class CyclePeopleTest extends TestCase
{
    use PerformanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /**
     * @param  array<int, Department>  $units
     * @return Collection<int, CyclePerson>
     */
    private function inCycle(array $units = []): Collection
    {
        return app(CyclePeople::class)->for($this->cycle($units));
    }

    private function assertPlaced(?CyclePerson $person, ?string $unit, ?string $division, ?string $evaluator): void
    {
        $this->assertNotNull($person);
        $this->assertSame(
            [$unit === null ? null : $this->units[$unit]->id, $division === null ? null : $this->units[$division]->id, $evaluator === null ? null : $this->people[$evaluator]->id],
            [$person->departmentId, $person->divisionId, $person->evaluatorId],
        );
    }

    /** Move someone on a given day, as HR does. */
    private function move(string $who, string $unit, string $on): void
    {
        $this->today($on);
        $this->people[$who]->update(['department_id' => $this->units[$unit]->id]);
        $this->today('2027-04-03');
    }

    public function test_everyone_but_the_general_manager_is_in(): void
    {
        $everyone = collect($this->people)->except('gm')->pluck('id')->sort()->values()->all();

        $cycle = $this->cycle();
        $this->assertSame($everyone, app(CyclePeople::class)->for($cycle)->keys()->all());

        $this->people['gm']->update(['department_id' => $this->units['bod']->id]);
        $this->assertSame($everyone, app(CyclePeople::class)->for($cycle)->keys()->all());
    }

    public function test_evaluators_follow_the_tree(): void
    {
        $cycle = $this->cycle();
        $people = app(CyclePeople::class)->for($cycle);
        $of = fn (string $who): ?CyclePerson => $people[$this->people[$who]->id] ?? null;

        $this->assertPlaced($of('staff'), 'a1', 'a', 'headA1');
        $this->assertPlaced($of('headA1'), 'a1', 'a', 'headA');
        $this->assertPlaced($of('headA'), 'a', 'a', 'gm');
        $this->assertPlaced($of('clerk1'), 'hrp', 'hr', 'headPerf');
        $this->assertPlaced($of('headPerf'), 'hrp', 'hr', 'hrHead');
        $this->assertPlaced($of('hrHead'), 'hr', 'hr', 'gm');

        $this->units['a1']->update(['manager_id' => null]);
        $this->assertPlaced(app(CyclePeople::class)->for($cycle)[$this->people['staff']->id], 'a1', 'a', 'headA');
    }

    public function test_a_division_manager_filed_under_the_board_counts_with_their_division(): void
    {
        $people = $this->inCycle();

        foreach (['headB' => 'b', 'headA' => 'a'] as $who => $unit) {
            $person = $people[$this->people[$who]->id];
            $this->assertPlaced($person, $unit, $unit, 'gm');
            $this->assertFalse($person->boardOnly);
        }
    }

    /** A promotion closes a posting as a transfer does, and moves nobody. */
    public function test_a_new_title_or_grade_after_the_quarter_moves_no_manager(): void
    {
        $this->today('2027-04-02');
        $this->people['headB']->update(['job_title_id' => JobTitle::create(['name' => 'مدير أول'])->id]);
        $this->today('2027-04-03');

        $cycle = $this->cycle();
        $person = app(CyclePeople::class)->for($cycle)[$this->people['headB']->id];
        $this->assertPlaced($person, 'b', 'b', 'gm');
        $this->assertFalse($person->boardOnly);

        $cycle->units()->sync([$this->units['b']->id]);
        $this->assertSame([$this->people['headB']->id], app(CyclePeople::class)->for($cycle->fresh())->keys()->all());
    }

    /** No unit is under the board today; were one, it would not climb through it either. */
    public function test_a_unit_under_the_board_does_not_climb_through_it(): void
    {
        $this->units['bod1'] = Department::create(['name' => 'أمانة المجلس', 'code' => 'BOD1', 'level' => DepartmentLevel::Section->value, 'parent_id' => $this->units['bod']->id]);
        $this->units['bod']->update(['manager_id' => $this->person($this->units['a'])->id]);
        $clerk = $this->person($this->units['bod1']);
        $cycle = $this->cycle();

        $this->assertPlaced(app(CyclePeople::class)->for($cycle)[$clerk->id], 'bod1', 'bod', 'gm');

        $this->people['secretary'] = $this->person($this->units['bod1']);
        $this->units['bod1']->update(['manager_id' => $this->people['secretary']->id]);
        $people = app(CyclePeople::class)->for($cycle);
        $this->assertPlaced($people[$clerk->id], 'bod1', 'bod', 'secretary');
        $this->assertPlaced($people[$this->people['secretary']->id], 'bod1', 'bod', 'gm');
    }

    public function test_the_board_is_no_step_in_the_chain(): void
    {
        $member = $this->person($this->units['bod']);
        $cycle = $this->cycle();
        $read = fn (): CyclePerson => app(CyclePeople::class)->for($cycle)[$member->id];

        $this->assertPlaced($read(), 'bod', 'bod', 'gm');
        $this->assertTrue($read()->boardOnly);

        $this->units['bod']->update(['manager_id' => $this->person($this->units['a'])->id]);
        $this->assertPlaced($read(), 'bod', 'bod', 'gm');
    }

    /** Managing the board's unit, were HR to fill that post, is managing nothing. */
    public function test_managing_the_boards_unit_places_nobody_in_it(): void
    {
        $chair = $this->person($this->units['a']);
        $this->units['bod']->update(['manager_id' => $chair->id]);

        $this->assertPlaced($this->inCycle()[$chair->id], 'a', 'a', 'headA');
    }

    public function test_a_transfer_after_the_quarter_changes_nothing(): void
    {
        $this->move('staff', 'b', '2027-04-02');
        $this->move('staff2', 'b', '2027-03-30');
        // headA1 now runs B, and was moved to it; A1's post is vacant.
        $this->move('headA1', 'b', '2027-04-02');
        $this->units['a1']->update(['manager_id' => null]);
        $this->units['b']->update(['manager_id' => $this->people['headA1']->id]);

        $people = $this->inCycle();

        $this->assertSame($this->units['a1']->id, $people[$this->people['staff']->id]->departmentId);
        $this->assertSame($this->units['b']->id, $people[$this->people['staff2']->id]->departmentId);
        $this->assertSame($this->people['headA1']->id, $people[$this->people['staff2']->id]->evaluatorId);
        $this->assertSame($this->units['a1']->id, $people[$this->people['headA1']->id]->departmentId);
    }

    public function test_the_job_title_is_the_one_held_on_the_last_day(): void
    {
        [$before, $after] = [JobTitle::create(['name' => 'مساح'])->id, JobTitle::create(['name' => 'مهندس'])->id];
        $this->today('2027-01-10');
        $this->people['staff']->update(['job_title_id' => $before]);
        $this->today('2027-04-02');
        $this->people['staff']->update(['job_title_id' => $after]);
        $this->today('2027-04-03');

        $this->assertSame($before, $this->inCycle()[$this->people['staff']->id]->jobTitleId);
    }

    public function test_who_worked_any_part_of_the_quarter_is_in(): void
    {
        $unit = $this->units['a1'];
        $hired = fn (?string $on): Employee => $this->person($unit, ['hire_date' => $on]);
        $left = function (?string $on, bool $delete = false) use ($unit): Employee {
            $employee = $this->person($unit, ['status' => EmployeeStatus::Terminated, 'termination_date' => $on]);
            if ($delete) {
                $employee->delete();
            }

            return $employee;
        };

        [$lastDay, $after, $undatedHire] = [$hired('2027-03-31'), $hired('2027-04-01'), $hired(null)];
        [$firstDay, $before, $deleted] = [$left('2027-01-01'), $left('2026-12-31'), $left('2027-02-10', delete: true)];
        $undated = $left(null);
        $mistake = $this->person($unit);
        $mistake->delete();

        $people = $this->inCycle();
        $span = static fn (Employee $employee): ?array => isset($people[$employee->id]) ? [$people[$employee->id]->from, $people[$employee->id]->to] : null;

        $this->assertSame(['2027-03-31', '2027-03-31'], $span($lastDay));
        $this->assertNull($span($after));
        $this->assertSame(['2027-01-01', '2027-03-31'], $span($undatedHire));
        $this->assertSame(['2027-01-01', '2027-01-01'], $span($firstDay));
        $this->assertNull($span($before));
        $this->assertSame(['2027-01-01', '2027-02-10'], $span($deleted));
        $this->assertNull($span($undated));
        $this->assertNull($span($mistake));

        $this->assertSame([$undated->id], app(CyclePeople::class)->undated()->pluck('id')->all());
    }

    public function test_chosen_units_bring_their_subtree(): void
    {
        $ids = fn (string ...$who): array => collect($who)->map(fn (string $key): int => $this->people[$key]->id)->sort()->values()->all();
        $unplaced = $this->person(null);
        $cycle = $this->cycle([$this->units['a']]);
        $read = fn () => app(CyclePeople::class)->for($cycle->refresh());

        $this->assertSame($ids('headA', 'headA1', 'staff', 'staff2'), $read()->keys()->all());

        $cycle->units()->sync([$this->units['b']->id]);
        $this->assertSame($ids('headB'), $read()->keys()->all());

        $cycle->units()->sync([]);
        $this->assertPlaced($read()[$unplaced->id], null, null, null);
    }

    /** Or a pilot on a unit dissolved before the start becomes the whole company's. */
    public function test_a_chosen_unit_deleted_since_still_bounds_the_cycle(): void
    {
        foreach (['headA1', 'staff', 'staff2'] as $who) {
            $ids[] = $this->people[$who]->id;
        }
        $cycle = $this->cycle([$this->units['a1']]);
        $this->units['a1']->delete();

        $this->assertSame($ids, app(CyclePeople::class)->for($cycle->fresh())->keys()->all());
        $this->assertSame([$this->units['a1']->id], $cycle->fresh()->units->modelKeys());
    }

    /** Readiness asks HR to place them, so placing them must settle it. */
    public function test_placing_someone_who_had_no_unit_settles_it(): void
    {
        $title = JobTitle::create(['name' => 'سائق'])->id;
        $unplaced = $this->person(null, ['job_title_id' => $title]);
        $unplaced->update(['department_id' => $this->units['a1']->id]);

        $this->assertPlaced($this->inCycle()[$unplaced->id], 'a1', 'a', 'headA1');
    }

    public function test_a_dissolved_unit_still_finds_a_manager(): void
    {
        $office = Department::create(['name' => 'مكتب', 'code' => 'A11', 'level' => DepartmentLevel::Office->value, 'parent_id' => $this->units['a1']->id]);
        $person = $this->person($office);
        $office->delete();
        $this->units['a11'] = $office;

        $this->assertPlaced($this->inCycle([$this->units['a']])[$person->id], 'a11', 'a', 'headA1');
    }

    public function test_the_cost_does_not_grow_with_the_company(): void
    {
        $cycle = $this->cycle();
        $count = function () use ($cycle): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(CyclePeople::class)->for($cycle->fresh());

            return count(DB::getQueryLog());
        };

        $before = $count();
        for ($i = 0; $i < 40; $i++) {
            $this->person($this->units['a1']);
        }

        $this->assertSame($before, $count());
    }
}
