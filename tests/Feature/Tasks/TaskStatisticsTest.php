<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Models\Employee;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * HR's view (tasks design §9.4, T16.3; plan F8–F10, Q14, Q16): counts and
 * ratios per employee and unit, never what a task says. Today is Monday
 * 2027-03-15.
 */
class TaskStatisticsTest extends TestCase
{
    use RefreshDatabase;
    use TaskFixtures;

    private const PERMISSION = 'tasks.statistics.view';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTasks();
    }

    protected function tearDown(): void
    {
        $this->tearDownTasks();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $query */
    private function statistics(array $query = ['from' => '2027-03-01', 'to' => '2027-03-14']): TestResponse
    {
        return $this->getJson('/api/tasks/statistics?'.http_build_query($query));
    }

    /** @param  array<string, mixed>  $state */
    private function due(Employee $assignee, string $date, array $state = []): Task
    {
        $assigner = $assignee->is($this->people['staffB']) ? $this->people['headB'] : $this->people['headA1'];

        return $this->dueTask($assigner, $assignee, $date, $state);
    }

    /** @return array<string, mixed> */
    private function done(string $on): array
    {
        return ['status' => TaskStatus::Done, 'done_on' => $on, 'done_at' => $on.' 10:00:00'];
    }

    /** @return array<int, int> */
    private function employeeIds(TestResponse $response): array
    {
        return array_map(static fn (array $row): int => $row['employee']['id'], $response->json('data.employees'));
    }

    private function staffWork(): void
    {
        $staff = $this->people['staff'];
        $this->due($staff, '2027-03-01', $this->done('2027-03-01'));
        $this->due($staff, '2027-03-02', $this->done('2027-03-02'));
        $this->due($staff, '2027-03-03', $this->done('2027-03-08'));
        $this->due($staff, '2027-03-04');
    }

    public function test_statistics_need_the_permission(): void
    {
        $this->actingAsUserWithPermissions([]);
        $this->statistics()->assertForbidden();

        $this->actingAsUserWithPermissions([self::PERMISSION]);
        $this->statistics()->assertOk();
    }

    public function test_statistics_give_counts_and_rates_per_employee_and_unit(): void
    {
        $this->staffWork();
        $this->due($this->people['staff2'], '2027-03-01', $this->done('2027-03-01'));
        $this->actingAsUserWithPermissions([self::PERMISSION]);

        $response = $this->statistics()->assertOk()
            ->assertJsonPath('data.from', '2027-03-01')
            ->assertJsonPath('data.to', '2027-03-14');

        $this->assertEqualsCanonicalizing([$this->people['staff']->id, $this->people['staff2']->id], $this->employeeIds($response));

        $rows = collect($response->json('data.employees'))->keyBy('employee.id');
        $staff = $rows[$this->people['staff']->id];
        $this->assertSame(['id' => $this->units['a1']->id, 'name' => 'قسم أ-1'], $staff['department']);
        $this->assertSame([4, 2, 1, 1, 62.5, true], [$staff['counted'], $staff['on_time'], $staff['late'], $staff['not_done'], $staff['on_time_rate'], $staff['applicable']]);
        $this->assertFalse($rows[$this->people['staff2']->id]['applicable']);

        $this->assertCount(1, $response->json('data.units'));
        $unit = $response->json('data.units.0');
        $this->assertSame($this->units['a1']->id, $unit['department']['id']);
        $this->assertSame([2, 5, 3, 1, 1, 70], [$unit['employees'], $unit['counted'], $unit['on_time'], $unit['late'], $unit['not_done'], $unit['on_time_rate']]);

        $totals = $response->json('data.totals');
        $this->assertSame([2, 5, 3, 70], [$totals['employees'], $totals['counted'], $totals['on_time'], $totals['on_time_rate']]);
    }

    public function test_statistics_hold_no_task_contents(): void
    {
        $this->task($this->people['headA1'], $this->people['staff'], ['title' => 'عنوان سري', 'description' => 'وصف سري', 'due_date' => '2027-03-16']);
        $this->actingAsUserWithPermissions([self::PERMISSION]);

        $response = $this->statistics(['from' => '2027-03-01', 'to' => '2027-03-31'])->assertOk();

        $this->assertSame([$this->people['staff']->id], $this->employeeIds($response));
        $this->assertStringNotContainsString('عنوان سري', $response->getContent());
        $this->assertStringNotContainsString('وصف سري', $response->getContent());
    }

    public function test_a_moved_employee_counts_in_their_current_unit_only(): void
    {
        $this->staffWork();
        $this->people['staff']->forceFill(['department_id' => $this->units['b']->id])->save();

        $this->actingAsScopedUser([self::PERMISSION], ScopeType::Unit, $this->units['a']->id);
        $this->assertSame([], $this->employeeIds($this->statistics()->assertOk()));

        $this->actingAsScopedUser([self::PERMISSION], ScopeType::Unit, $this->units['b']->id);
        $response = $this->statistics()->assertOk();
        $this->assertSame([$this->people['staff']->id], $this->employeeIds($response));
        $this->assertSame(4, $response->json('data.employees.0.counted'));
        $this->assertSame($this->units['b']->id, $response->json('data.units.0.department.id'));
    }

    public function test_a_departed_employee_still_counts(): void
    {
        $this->due($this->people['staff2'], '2027-03-01', $this->done('2027-03-01'));
        $this->people['staff2']->delete();
        $this->actingAsUserWithPermissions([self::PERMISSION]);

        $this->assertSame([$this->people['staff2']->id], $this->employeeIds($this->statistics()->assertOk()));
    }

    public function test_the_range_is_required_capped_and_takes_a_month(): void
    {
        $this->actingAsUserWithPermissions([self::PERMISSION]);

        $this->statistics(['to' => '2027-03-14'])->assertUnprocessable()
            ->assertJsonValidationErrors(['from' => 'تاريخ البداية مطلوب.']);
        $this->statistics(['from' => '2027-01-01', 'to' => '2027-04-05'])->assertUnprocessable()
            ->assertJsonValidationErrors(['to' => 'النطاق الزمني المحدد طويل جداً (الحد الأقصى ٩٢ يوماً).']);
        $this->statistics(['month' => 3, 'year' => 2027])->assertOk()
            ->assertJsonPath('data.from', '2027-03-01')
            ->assertJsonPath('data.to', '2027-03-31');
    }

    public function test_filters_narrow_to_a_unit_or_an_employee(): void
    {
        $this->staffWork();
        $this->due($this->people['staffB'], '2027-03-01');
        $this->actingAsUserWithPermissions([self::PERMISSION]);

        $this->assertSame([$this->people['staffB']->id], $this->employeeIds(
            $this->statistics(['from' => '2027-03-01', 'to' => '2027-03-14', 'department_id' => $this->units['b']->id])->assertOk(),
        ));
        $this->assertSame([$this->people['staff']->id], $this->employeeIds(
            $this->statistics(['from' => '2027-03-01', 'to' => '2027-03-14', 'employee_id' => $this->people['staff']->id])->assertOk(),
        ));
    }
}
