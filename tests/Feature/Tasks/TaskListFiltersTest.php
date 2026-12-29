<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * The lists' open and closed states and the title search (API doc §22.2;
 * tasks piece 5, Q19).
 */
class TaskListFiltersTest extends TestCase
{
    use RefreshDatabase;
    use TaskFixtures;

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

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, int>
     */
    private function ids(array $query): array
    {
        return array_column($this->getJson('/api/tasks?'.http_build_query($query))->assertOk()->json('data'), 'id');
    }

    /** One task in each status, due a day apart: new first, cancelled last. */
    private function oneOfEach(): array
    {
        $tasks = [];

        foreach (TaskStatus::cases() as $i => $status) {
            $tasks[$status->value] = $this->dueTask(
                $this->people['headA1'],
                $this->people['staff'],
                '2027-03-'.(20 + $i),
                ['status' => $status] + ($status === TaskStatus::Done ? ['done_on' => '2027-03-15', 'done_at' => now()] : []),
            )->id;
        }

        return $tasks;
    }

    public function test_open_lists_new_in_progress_and_submitted_oldest_due_first(): void
    {
        $tasks = $this->oneOfEach();
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame([$tasks[1], $tasks[2], $tasks[3]], $this->ids(['view' => 'assigned_by_me', 'state' => 'open']));
    }

    public function test_closed_lists_done_and_cancelled_newest_due_first(): void
    {
        $tasks = $this->oneOfEach();
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame([$tasks[5], $tasks[4]], $this->ids(['view' => 'assigned_by_me', 'state' => 'closed']));
    }

    public function test_closed_combines_with_a_status(): void
    {
        $tasks = $this->oneOfEach();
        $later = $this->dueTask($this->people['headA1'], $this->people['staff'], '2027-03-30', ['status' => TaskStatus::Done, 'done_on' => '2027-03-15', 'done_at' => now()]);
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame([$later->id, $tasks[4]], $this->ids(['state' => 'closed', 'status' => 4]));
    }

    public function test_search_matches_the_title_and_takes_percent_literally(): void
    {
        $percent = $this->task($this->people['headA1'], $this->people['staff'], ['title' => 'خصم 50% للعملاء']);
        $this->task($this->people['headA1'], $this->people['staff'], ['title' => 'خصم 500 للعملاء']);
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame([$percent->id], $this->ids(['search' => '50%']));
        $this->assertCount(2, $this->ids(['search' => 'خصم']));
        $this->assertCount(2, $this->ids(['search' => '']));
    }

    public function test_search_never_widens_what_the_caller_sees(): void
    {
        $this->task($this->people['headA1'], $this->people['staff'], ['title' => 'سري للغاية']);
        $this->actingAsPerson($this->people['staffB']);

        $this->assertSame([], $this->ids(['search' => 'سري للغاية']));
    }

    public function test_the_order_without_state_is_unchanged(): void
    {
        $tasks = $this->oneOfEach();
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame(array_values($tasks), $this->ids(['view' => 'assigned_by_me']));
        $this->assertSame(5, Task::count());
    }

    public function test_a_bad_state_or_a_long_search_is_refused(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $this->getJson('/api/tasks?state=late')->assertUnprocessable()
            ->assertJsonPath('errors.state.0', 'الحالة غير صالحة.');
        $this->getJson('/api/tasks?search='.str_repeat('a', 201))->assertUnprocessable()
            ->assertJsonPath('errors.search.0', 'نص البحث لا يزيد على 200 حرف.');
    }
}
