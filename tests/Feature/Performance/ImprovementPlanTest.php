<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PlanStatus;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Services\ImprovementPlans;
use App\Modules\Performance\Support\Quarter;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Services\TaskPerformance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

class ImprovementPlanTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRoute();
        foreach (['staff', 'staff2', 'headB', 'headA'] as $person) {
            $this->user($person);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function planOf(string $person): ?ImprovementPlan
    {
        return ImprovementPlan::query()->where('employee_id', $this->people[$person]->id)->first();
    }

    private function open(ImprovementPlan $plan, string $as): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/plans/{$plan->id}");
    }

    /** @param  array<string, mixed>  $more */
    private function add(ImprovementPlan $plan, string $as, array $more = []): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->postJson("/api/performance/plans/{$plan->id}/tasks", $more + ['title' => 'تقرير أسبوعي', 'due_date' => '2027-05-10']);
    }

    /** @return array<int, string> */
    private function listed(string $as, string $query = ''): array
    {
        Sanctum::actingAs($this->user($as));

        return array_map(fn (array $row): ?string => $this->nameOf($row['employee']['id']), $this->getJson("/api/performance/plans?{$query}")->assertOk()->json('data'));
    }

    public function test_a_result_under_fifty_opens_a_plan(): void
    {
        $this->publish('staff2', result: 50.0);
        $this->assertSame(0, ImprovementPlan::query()->count());

        $evaluation = $this->publish('staff', result: 49.9);
        $plan = $this->planOf('staff');
        $this->assertSame([$evaluation->id, PlanStatus::Open, '2027-04-03', '2027-06-30'],
            [(int) $plan->evaluation_id, $plan->status, $plan->opened_on->toDateString(), $plan->ends_on->toDateString()]);
    }

    /** @return array<string, array{string, string}> */
    public static function ends(): array
    {
        return [
            'published in April'    => ['2027-04-25', '2027-06-30'],
            'thirty days left'      => ['2027-05-31', '2027-06-30'],
            'twenty-nine days left' => ['2027-06-01', '2027-09-30'],
            'two quarters later'    => ['2027-09-15', '2027-12-31'],
        ];
    }

    #[DataProvider('ends')]
    public function test_the_plans_end(string $publishedOn, string $endsOn): void
    {
        $this->assertSame($endsOn, ImprovementPlans::endsOn(new Quarter(2027, 1), $publishedOn));
    }

    public function test_a_manager_adds_a_task(): void
    {
        $this->publish('staff', 2);
        $plan = $this->planOf('staff');
        $this->add($plan, 'headA1', ['assignee_id' => $this->people['headB']->id])->assertCreated()
            ->assertJsonPath('message', 'تم إسناد المهمة.')
            ->assertJsonPath('data.assignee.id', $this->people['staff']->id)
            ->assertJsonPath('data.improvement_plan', ['id' => $plan->id, 'label' => 'ضمن خطة التحسين']);
        $this->add($plan, 'headA', ['title' => 'تدريب'])->assertCreated();

        $task = Task::query()->where('title', 'تقرير أسبوعي')->sole();
        $this->assertSame([$plan->id, $this->people['headA1']->id, TaskStatus::New], [(int) $task->improvement_plan_id, (int) $task->assigned_by, $task->status]);
        $this->assertSame(2, app(TaskPerformance::class)->summarise([$this->people['staff']->id], '2027-04-01', '2027-06-30')[$this->people['staff']->id]['upcoming']);

        $this->open($plan, 'headA1')->assertOk()->assertJsonPath('data.tasks_count', 2)->assertJsonPath('data.can_add_task', true)
            ->assertJsonPath('data.tasks.0', ['id' => $task->id, 'title' => 'تقرير أسبوعي', 'due_date' => '2027-05-10', 'status' => 1, 'status_label' => 'جديدة', 'outcome' => 'upcoming', 'can_open' => true]);
        $this->add($plan, 'headB')->assertForbidden();
        $this->add($plan, 'hrHead')->assertForbidden();
        $this->open($plan, 'hrHead')->assertOk()->assertJsonPath('data.can_add_task', false)
            ->assertJsonPath('data.tasks.0.can_open', false);
        $this->assertSame(2, Task::query()->count());
    }

    public function test_a_collaborator_is_not_told_of_the_plan(): void
    {
        $this->publish('staff', 2);
        $this->add($this->planOf('staff'), 'headA1', ['collaborator_ids' => [$this->people['headB']->id]])->assertCreated();
        $task = Task::query()->sole();

        foreach (['staff' => $this->planOf('staff')->id, 'headA' => $this->planOf('staff')->id, 'headB' => null] as $person => $plan) {
            Sanctum::actingAs($this->user($person));
            $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('data.improvement_plan.id', $plan);
        }
    }

    public function test_a_task_stays_inside_the_plan(): void
    {
        $this->publish('staff', 2);
        $plan = $this->planOf('staff');
        $this->add($plan, 'headA1', ['due_date' => '2027-07-01'])->assertUnprocessable()
            ->assertJsonPath('errors.due_date.0', 'الموعد يجب أن يكون ضمن مدة الخطة (حتى 2027-06-30).');
        $this->add($plan, 'headA1', ['due_date' => '2027-04-02'])->assertUnprocessable()->assertJsonValidationErrors(['due_date']);
        $this->add($plan, 'headA1', ['due_date' => '2027-06-30'])->assertCreated();

        $plan->update(['status' => PlanStatus::Ended]);
        $this->add($plan, 'headA1')->assertUnprocessable()->assertJsonPath('message', 'هذه الخطة ليست مفتوحة.');
    }

    public function test_the_general_task_form_cannot_name_a_plan(): void
    {
        $this->publish('staff', 2);
        Sanctum::actingAs($this->user('headA1'));
        $this->postJson('/api/tasks', ['title' => 'مهمة', 'assignee_id' => $this->people['staff']->id, 'due_date' => '2027-05-10', 'improvement_plan_id' => $this->planOf('staff')->id])
            ->assertCreated()->assertJsonPath('data.improvement_plan', null);

        $this->assertNull(Task::query()->sole()->improvement_plan_id);
    }

    public function test_empty_plans_are_listed(): void
    {
        foreach (['staff', 'staff2', 'headB'] as $person) {
            $this->publish($person, 2);
        }
        $this->add($this->planOf('staff'), 'headA1')->assertCreated();

        $this->assertEqualsCanonicalizing(['staff2', 'headB'], $this->listed('hrHead', 'state=empty'));
        $this->assertEqualsCanonicalizing(['staff', 'staff2', 'headB'], $this->listed('gm', 'state=open'));
        $this->assertEqualsCanonicalizing(['staff', 'staff2'], $this->listed('headA1'));
        $this->assertSame(['staff'], $this->listed('headA1', 'search='.$this->people['staff']->employee_number));

        Task::query()->sole()->update(['status' => TaskStatus::Cancelled]);
        $this->assertContains('staff', $this->listed('hrHead', 'state=empty'));

        $reader = $this->person($this->units['hr']);
        $this->people['reader'] = $reader;
        $this->grant($this->user('reader'), 'performance.evaluations.view', $this->units['b']);
        $this->assertSame(['headB'], $this->listed('reader'));
    }

    public function test_the_employee_never_reaches_their_plan(): void
    {
        $this->publish('headA1', 2);
        $plan = $this->planOf('headA1');
        $this->grant($this->user('headA1'), 'performance.evaluations.view');

        $this->open($plan, 'headA1')->assertForbidden();
        $this->add($plan, 'headA1')->assertForbidden();
        $this->assertSame([], $this->listed('headA1'));
        $this->assertStringNotContainsString('result', $this->open($plan, 'headA')->assertOk()->getContent());
    }

    public function test_a_plan_ends_with_its_tasks_shown(): void
    {
        $this->publish('staff', 2);
        $plan = $this->planOf('staff');
        $this->add($plan, 'headA1')->assertCreated();

        $this->assertSame(0, app(ImprovementPlans::class)->endThose('2027-06-30'));
        $this->today('2027-07-01');
        $this->assertSame(1, app(ImprovementPlans::class)->endThose('2027-07-01'));
        $this->open($plan, 'headA1')->assertOk()->assertJsonPath('data.status.label', 'منتهية')->assertJsonPath('data.can_add_task', false)
            ->assertJsonPath('data.tasks.0.outcome', 'not_done');
        $this->assertSame([['staff'], []], [$this->listed('headA1', 'state=ended'), $this->listed('headA1', 'state=open')]);
    }

    public function test_a_result_lifted_or_withdrawn_cancels_the_plan(): void
    {
        $evaluation = $this->publish('staff', 2);
        $this->add($this->planOf('staff'), 'headA1')->assertCreated();
        $plans = app(ImprovementPlans::class);

        $this->assertNull($plans->follow($evaluation, 50.0));
        $this->assertSame(PlanStatus::Cancelled, $this->planOf('staff')->status);
        Sanctum::actingAs($this->user('headA1'));
        $this->getJson('/api/tasks/'.Task::query()->sole()->id)->assertOk()->assertJsonPath('data.improvement_plan', null);

        $this->today('2027-06-05');
        $this->assertNotNull($plans->follow($evaluation, 40.0));
        $this->assertSame([PlanStatus::Open, '2027-06-05', '2027-09-30'], [$this->planOf('staff')->status, $this->planOf('staff')->opened_on->toDateString(), $this->planOf('staff')->ends_on->toDateString()]);
        // Open already: its end stands.
        $this->today('2027-07-05');
        $this->assertNull($plans->follow($evaluation, 30.0));
        $this->assertSame('2027-09-30', $this->planOf('staff')->ends_on->toDateString());
        $this->assertNull($plans->follow($evaluation, null));
        $this->assertSame(PlanStatus::Cancelled, $this->planOf('staff')->status);
        $this->assertSame(1, ImprovementPlan::query()->count());
    }

    public function test_a_leaver_gets_no_plan(): void
    {
        $this->toApproval('headB', 2);
        $this->people['headB']->update(['termination_date' => '2027-04-02']);
        $this->publish('headB', 2);

        $this->assertSame(EvaluationStatus::Published, $this->statusOf('headB'));
        $this->assertNull($this->planOf('headB'));
    }
}
