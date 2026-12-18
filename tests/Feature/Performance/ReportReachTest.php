<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\Reports\ReportReach;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** Whose results a report reads (evaluation design §13; plan R1, R2): those one is over, widened by the permission, never oneself. */
class ReportReachTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRoute();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    public function test_each_reads_those_they_are_over(): void
    {
        $this->assertSame(['staff', 'staff2'], $this->reached('headA1'));
        $this->assertSame(['headA1', 'staff', 'staff2'], $this->reached('headA'));
        $this->assertSame(array_values(array_diff($this->everyone(), ['gm'])), $this->reached('gm'));
        $this->assertSame(array_values(array_diff($this->everyone(), ['gm', 'hrHead'])), $this->reached('hrHead'));
        $this->assertSame(['clerk1', 'clerk2'], $this->reached('headPerf'));
        $this->assertSame([], $this->reached('staff'));
    }

    public function test_the_permission_widens_by_its_scope(): void
    {
        $this->grant($this->user('clerk1'), ReportReach::PERMISSION, $this->units['a']);

        $this->assertSame(['headA', 'headA1', 'staff', 'staff2'], $this->reached('clerk1'));
        $this->assertSame(['headA', 'headA1', 'staff', 'staff2'], $this->boardOf('clerk1'));
    }

    public function test_nobody_reaches_their_own(): void
    {
        $this->grant($this->user('headA1'), ReportReach::PERMISSION);

        $this->assertContains('staff', $this->reached('headA1'));
        $this->assertNotContains('headA1', $this->reached('headA1'));
        $this->assertNotContains('headA1', $this->boardOf('headA1'));
        $this->assertNotContains('gm', $this->boardOf('gm'));
    }

    public function test_a_successor_reaches_nothing_of_the_one_before(): void
    {
        $this->promote();

        $this->assertSame(['staff2'], $this->reached('staff'));
        $this->assertSame(['staff2'], $this->boardOf('staff'));
    }

    public function test_reaching_nobody_is_refused(): void
    {
        app(ReportReach::class)->assertAny($this->user('headA1'));
        app(ReportReach::class)->assertAny($this->user('hrHead'));
        app(ReportReach::class)->assertAny($this->grant($this->user('clerk2'), ReportReach::PERMISSION, $this->units['b']));

        $this->expectExceptionObject(PerformanceException::forbidden(ReportReach::CANNOT));
        app(ReportReach::class)->assertAny($this->user('staff'));
    }

    public function test_the_board_follows_todays_unit(): void
    {
        $this->assertSame(['staff', 'staff2'], $this->boardOf('headA1'));

        Employee::findOrFail($this->people['staff']->id)->update(['department_id' => $this->units['b']->id]);

        $this->assertSame(['staff2'], $this->boardOf('headA1'));
        $this->assertSame(['staff'], $this->boardOf('headB'));
    }

    /** @return list<string> the people of the evaluations reached, by name */
    private function reached(string $as): array
    {
        return $this->names(app(ReportReach::class)->evaluations($this->user($as))->pluck('employee_id')->all());
    }

    /** @return list<string> */
    private function boardOf(string $as): array
    {
        return $this->names(app(ReportReach::class)->employees($this->user($as))->pluck('id')->all());
    }

    /**
     * @param  array<int, int>  $ids
     * @return list<string>
     */
    private function names(array $ids): array
    {
        $names = array_map(fn (int $id): ?string => $this->nameOf($id), $ids);
        sort($names);

        return $names;
    }

    /** @return list<string> everyone in the fixture with an evaluation, by name */
    private function everyone(): array
    {
        return $this->names(PerformanceEvaluation::query()->pluck('employee_id')->all());
    }
}
