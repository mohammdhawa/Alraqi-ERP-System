<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Auth\Models\Notification;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Services\CyclePeople;
use App\Modules\Performance\Services\EntryPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** Posts change hands: whoever takes one is never over the one who held it, nor over their own manager. */
class SuccessionTest extends TestCase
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

    /** headA leaves the post, headA1 is promoted to it, and staff takes theirs. */
    private function promote(bool $filed = true): void
    {
        $this->units['a1']->update(['manager_id' => null]);
        $this->units['a']->update(['manager_id' => $this->people['headA1']->id]);
        $this->units['a1']->update(['manager_id' => $this->people['staff']->id]);
        if ($filed) {
            Employee::findOrFail($this->people['headA1']->id)->update(['department_id' => $this->units['a']->id]);
        }
    }

    /** headA1 leaves the post to staff, and manages nothing. */
    private function replace(): void
    {
        $this->units['a1']->update(['manager_id' => $this->people['staff']->id]);
    }

    private function open(string $as, string $of): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}");
    }

    /** @return array<int, ?string> */
    private function listed(string $as, string $view): array
    {
        Sanctum::actingAs($this->user($as));

        return array_map(fn (array $row): ?string => $this->nameOf($row['employee']['id']), $this->getJson("/api/performance/evaluations?view={$view}")->assertOk()->json('data'));
    }

    public function test_a_successor_reads_nothing_of_the_one_before(): void
    {
        $this->publish('headA1', 3);
        $this->publish('staff2');

        $this->replace();
        $this->assertSame(['staff2'], $this->listed('staff', 'unit'));
        $this->open('staff', 'headA1')->assertForbidden();
        $this->open('headA', 'headA1')->assertOk();

        $this->promote();
        $this->assertSame(['staff2'], $this->listed('staff', 'unit'));
        $this->open('staff', 'headA1')->assertForbidden();
        $this->assertSame(['staff2'], $this->listed('headA1', 'unit'));
    }

    public function test_a_successor_decides_no_review_of_the_one_before(): void
    {
        $this->publish('headA1', 3);
        $this->promote();
        Sanctum::actingAs($this->user('headA1'));
        $this->postJson("/api/me/evaluations/{$this->evaluationOf('headA1')->id}/review-request", ['reason' => 'لا تعكس النتيجة عملي'])->assertOk();

        $this->assertSame([], $this->listed('staff', 'awaiting_me'));
        $this->assertSame(['headA1'], $this->listed('gm', 'awaiting_me'));
    }

    public function test_a_successor_reviews_nothing_of_the_one_before(): void
    {
        $this->submitPart('headA1', EvaluationPart::Manager, $this->user('headA'));
        $this->promote();
        $this->submitPart('headA1', EvaluationPart::Hr, $this->user('clerk1'));

        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('headA1'));
        $this->open('staff', 'headA1')->assertForbidden();
    }

    public function test_one_promoted_is_not_judged_by_who_follows_them(): void
    {
        // staff now manages A, and staff2 the section staff was evaluated in.
        $this->submitPart('staff', EvaluationPart::Manager, $this->user('headA1'));
        $this->units['a1']->update(['manager_id' => null]);
        $this->units['a']->update(['manager_id' => $this->people['staff']->id]);
        $this->units['a1']->update(['manager_id' => $this->people['staff2']->id]);
        $this->submitPart('staff', EvaluationPart::Hr, $this->user('clerk1'));

        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff'));
        $this->open('staff2', 'staff')->assertForbidden();
    }

    public function test_a_late_part_never_passes_to_a_successor(): void
    {
        $this->promote();
        $this->today('2027-05-20');
        $mayEnter = fn (string $person, string $of): bool => app(EntryPeople::class)->mayEnter($this->evaluationOf($of), EvaluationPart::Manager, $this->user($person));

        $this->assertSame([false, true], [$mayEnter('staff', 'headA1'), $mayEnter('gm', 'headA1')]);
        $this->assertSame([true, true], [$mayEnter('headA1', 'staff2'), $mayEnter('headA1', 'staff')]);
    }

    public function test_a_cycle_started_after_a_promotion_asks_the_one_above(): void
    {
        $this->promote();
        $headA1 = app(CyclePeople::class)->for($this->cycle)[$this->people['headA1']->id];
        $this->assertSame($this->people['gm']->id, $headA1->evaluatorId);

        $this->assertSame([true, false], [(bool) $this->evaluationOf('headB')->as_manager, (bool) $this->evaluationOf('staff')->as_manager]);
    }

    public function test_a_plan_is_the_managers_of_today(): void
    {
        // The board's recorded manager is no step.
        $this->people['boardman'] = $this->person($this->units['bod']);
        $this->units['bod']->update(['manager_id' => $this->people['boardman']->id]);
        $this->publish('headB', result: 40.0);
        $told = fn (): array => Notification::query()->where('type', 'performance.plan_opened')->get()
            ->map(fn (Notification $sent): ?string => collect(array_keys($this->people))->first(fn (string $person): bool => $this->user($person)->id === (int) $sent->user_id))->all();
        $this->assertSame(['gm'], $told());
        $this->today('2027-04-10');
        $this->artisan('performance:daily')->assertSuccessful();
        $this->assertSame(['gm', 'gm'], $told());

        // Promoted, though still filed in the unit they left.
        $this->today('2027-04-11');
        $this->publish('headA1', result: 40.0);
        $this->promote(filed: false);
        $plan = ImprovementPlan::query()->where('employee_id', $this->people['headA1']->id)->sole();
        Sanctum::actingAs($this->user('staff'));
        $this->getJson("/api/performance/plans/{$plan->id}")->assertForbidden();
        $this->assertSame([], $this->getJson('/api/performance/plans')->assertOk()->json('data'));
    }

    public function test_nobody_writes_notes_about_their_manager(): void
    {
        $this->promote();
        Sanctum::actingAs($this->user('staff'));
        $note = fn (string $about): TestResponse => $this->postJson('/api/performance/notes', ['employee_id' => $this->people[$about]->id, 'body' => 'ملاحظة عن العمل', 'noted_on' => '2027-03-20']);
        $note('headA1')->assertForbidden();
        $note('staff2')->assertCreated();
    }
}
