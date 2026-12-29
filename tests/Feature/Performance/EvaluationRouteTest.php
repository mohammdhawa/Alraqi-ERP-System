<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\EntryPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** Entry is due on 04-13; a review that begins on 04-05 has until 04-10. */
class EvaluationRouteTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    private const NOT_YOURS = 'هذا التقييم لا ينتظر قرارك.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRoute();
        $this->today('2027-04-05');
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function pass(string $as, string $of, ?string $reason = null): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->postJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}/pass", array_filter(['reason' => $reason]));
    }

    /** @param  array<int, string>  $parts */
    private function sendBack(string $as, string $of, array $parts = ['manager'], string $reason = 'راجع درجة الجودة'): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->postJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}/return", ['parts' => $parts, 'reason' => $reason]);
    }

    /** @return array<int, PerformanceEventType> */
    private function events(string $of): array
    {
        return $this->evaluationOf($of)->events->pluck('type')->all();
    }

    /** @return array<int, string> who may enter the manager's part now */
    private function entering(string $of): array
    {
        $evaluation = $this->evaluationOf($of);

        return array_values(array_filter(array_keys($this->people),
            fn (string $person): bool => app(EntryPeople::class)->mayEnter($evaluation, EvaluationPart::Manager, $this->user($person))));
    }

    public function test_the_whole_route(): void
    {
        $this->complete('staff');

        $this->pass('headA', 'staff')->assertOk()
            ->assertJsonPath('message', 'تم اعتماد الخطوة.')
            ->assertJsonPath('data', ['id' => $this->evaluationOf('staff')->id, 'status' => EvaluationStatus::Verification->value, 'status_label' => 'تحقق الموارد البشرية']);
        $this->pass('hrHead', 'staff')->assertOk()->assertJsonPath('data.status', EvaluationStatus::Approval->value);

        $this->assertSame([PerformanceEventType::PartSubmitted, PerformanceEventType::PartSubmitted, PerformanceEventType::Reviewed, PerformanceEventType::Verified], $this->events('staff'));
        $this->assertSame([$this->user('headA')->id, $this->user('hrHead')->id], $this->evaluationOf('staff')->events->slice(2)->pluck('actor_id')->values()->all());
        $this->pass('gm', 'staff')->assertUnprocessable()->assertJsonPath('message', 'يُعتمد هذا التقييم مع دفعة إدارته.');
    }

    public function test_only_the_holder_decides(): void
    {
        $this->complete('staff');
        $administrator = User::factory()->create(['employee_id' => null]);
        $administrator->roles()->attach(Role::where('name', User::SUPER_ADMIN_ROLE)->value('id'));
        PermissionCache::flush();

        foreach (['headA1', 'headB', 'gm', 'hrHead', 'clerk1', 'staff'] as $other) {
            $this->pass($other, 'staff')->assertForbidden()->assertJsonPath('message', self::NOT_YOURS);
            $this->sendBack($other, 'staff')->assertForbidden();
        }
        Sanctum::actingAs($administrator->fresh());
        $this->postJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}/pass")->assertForbidden();
        $this->pass('headA1', 'staff2')->assertForbidden();

        $this->assertSame(EvaluationStatus::Review, $this->statusOf('staff'));
    }

    public function test_a_step_is_taken_once(): void
    {
        $this->complete('staff');
        $this->pass('headA', 'staff')->assertOk();
        $this->pass('headA', 'staff')->assertForbidden();

        $this->assertCount(1, $this->evaluationOf('staff')->events->where('type', PerformanceEventType::Reviewed));
    }

    public function test_an_overdue_review_is_moved_on_by_hrs_manager(): void
    {
        $this->complete('staff');
        $this->complete('staff2');

        $this->today('2027-04-10');
        $this->pass('hrHead', 'staff', 'تأخرت المراجعة')->assertForbidden();

        $this->today('2027-04-11');
        $this->pass('hrHead', 'staff')->assertUnprocessable()->assertJsonPath('errors.reason', ['السبب مطلوب.']);
        $this->pass('hrHead', 'staff', 'تأخرت المراجعة')->assertOk()->assertJsonPath('data.status', EvaluationStatus::Verification->value);
        $event = $this->evaluationOf('staff')->events->last();
        $this->assertSame([PerformanceEventType::ReviewPassedOn, 'تأخرت المراجعة'], [$event->type, $event->data['reason']]);

        $this->pass('headA', 'staff2')->assertOk();
    }

    public function test_moving_a_review_on_twice_verifies_nothing(): void
    {
        foreach (['staff', 'staff2'] as $person) {
            $this->complete($person);
        }
        $this->today('2027-04-20');
        $this->pass('hrHead', 'staff', 'تأخرت المراجعة')->assertOk();
        $this->pass('hrHead', 'staff', 'تأخرت المراجعة')->assertUnprocessable()
            ->assertJsonPath('message', 'تغيّرت حالة هذا التقييم منذ فتحته. افتحه من جديد.');
        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff'));

        // Their reviewer got there first.
        $this->pass('headA', 'staff2')->assertOk();
        $this->pass('hrHead', 'staff2', 'تأخرت المراجعة')->assertUnprocessable();
        $this->assertNotContains(PerformanceEventType::Verified, $this->events('staff2'));
        $this->pass('hrHead', 'staff2')->assertOk();
        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('staff2'));
    }

    public function test_nobody_moves_on_their_own_overdue_review(): void
    {
        $this->complete('staff');
        $this->units['hr']->update(['manager_id' => $this->people['staff']->id]);
        $this->today('2027-04-11');

        $this->pass('staff', 'staff', 'تأخرت المراجعة')->assertForbidden();
    }

    public function test_too_few_weights_end_at_verification(): void
    {
        $this->complete('staff', notAvailable: [7, 8]);
        $this->pass('headA', 'staff')->assertOk();
        $this->pass('hrHead', 'staff')->assertOk()->assertJsonPath('data.status', EvaluationStatus::NotIssued->value);

        $this->assertSame(NotIssuedReason::NotEnoughCriteria, $this->evaluationOf('staff')->not_issued_reason);
        $this->assertSame([PerformanceEventType::Verified, PerformanceEventType::NotIssued], array_slice($this->events('staff'), -2));
    }

    public function test_the_last_one_completes_the_cycle(): void
    {
        PerformanceEvaluation::query()->whereNot('id', $this->evaluationOf('staff')->id)->update(['status' => EvaluationStatus::Published]);
        $this->complete('staff', notAvailable: [7, 8]);
        $this->pass('headA', 'staff');
        $this->assertSame(CycleStatus::Entry, $this->cycle->fresh()->status);

        $this->pass('hrHead', 'staff');
        $this->assertSame(CycleStatus::Completed, $this->cycle->fresh()->status);
    }

    public function test_a_returned_part_is_submitted_again(): void
    {
        $this->complete('staff');
        $this->sendBack('headA', 'staff')->assertOk()
            ->assertJsonPath('message', 'أُعيد التقييم.')
            ->assertJsonPath('data.status', EvaluationStatus::Entry->value);

        $staff = $this->evaluationOf('staff');
        $this->assertSame([false, true, null, null, null], [$staff->isSubmitted(EvaluationPart::Manager), $staff->isSubmitted(EvaluationPart::Hr), $staff->result, $staff->band, $staff->weights_scored]);
        // Equal, not same: MySQL 8 keeps a JSON object's keys in its own order.
        $this->assertEquals(['parts' => ['manager'], 'reason' => 'راجع درجة الجودة', 'from' => EvaluationStatus::Review->value], $staff->events->last()->data);

        Sanctum::actingAs($this->user('headA1'));
        $url = "/api/performance/evaluations/{$staff->id}/parts/manager";
        $this->getJson($url)->assertOk()->assertJsonPath('data.can_enter', true)->assertJsonPath('data.criteria.2.score', 4);
        $this->putJson($url, ['scores' => [4 => ['score' => 5, 'reason' => 'أُعيدت المراجعة']]])->assertOk();
        $this->postJson("{$url}/submit")->assertOk();

        // 15 × 5 and 55 × 4, over 70 × 5.
        $this->assertSame([EvaluationStatus::Review, '84.3'], [$this->statusOf('staff'), $this->evaluationOf('staff')->result]);
        $this->assertFalse($this->evaluationOf('staff')->supplementary);
    }

    public function test_both_parts_may_be_returned_at_once(): void
    {
        $this->complete('staff');
        $this->sendBack('headA', 'staff', ['manager', 'hr'])->assertOk();

        $staff = $this->evaluationOf('staff');
        $this->assertFalse($staff->isSubmitted(EvaluationPart::Manager) || $staff->isSubmitted(EvaluationPart::Hr));
        $this->complete('staff');
        $this->assertSame(EvaluationStatus::Review, $this->statusOf('staff'));
    }

    public function test_a_return_goes_through_every_step_again(): void
    {
        $this->complete('staff');
        $this->pass('headA', 'staff');
        $this->pass('hrHead', 'staff');
        $this->sendBack('gm', 'staff', ['hr'])->assertOk();
        $this->assertTrue($this->evaluationOf('staff')->supplementary);

        $this->complete('staff');
        $this->assertSame(EvaluationStatus::Review, $this->statusOf('staff'));
        $this->pass('headA', 'staff')->assertOk();
        $this->pass('hrHead', 'staff')->assertOk()->assertJsonPath('data.status', EvaluationStatus::Approval->value);
    }

    public function test_returning_gives_new_days(): void
    {
        $this->complete('staff');
        $this->today('2027-04-20');
        $this->assertSame([], array_diff(['gm', 'headA', 'headA1'], $this->entering('staff2')));
        $this->sendBack('headA', 'staff')->assertOk();

        $this->assertSame('2027-04-30', $this->evaluationOf('staff')->entry_due_on->toDateString());
        $this->assertSame(['headA1'], $this->entering('staff'));
        Sanctum::actingAs($this->user('headA1'));
        $this->getJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}/parts/manager")
            ->assertJsonPath('data.due_on', '2027-04-30')->assertJsonPath('data.late', false);

        $this->today('2027-04-30');
        $this->assertSame(['headA1'], $this->entering('staff'));
        $this->today('2027-05-01');
        $this->assertSame(['gm', 'headA', 'headA1'], $this->entering('staff'));
    }

    public function test_whoever_took_over_may_submit_again(): void
    {
        $this->today('2027-04-14');
        $this->submitPart('staff', EvaluationPart::Manager, $this->user('headA'));
        $this->complete('staff');
        $this->sendBack('hrHead', 'staff')->assertOk();

        $this->assertSame(['headA', 'headA1'], $this->entering('staff'));
        $this->submitPart('staff', EvaluationPart::Manager, $this->user('headA'));
        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff'));
    }

    public function test_a_scorer_without_the_permission_now_may_not(): void
    {
        $this->complete('staff');
        $this->sendBack('headA', 'staff', ['hr'])->assertOk();
        $this->user('clerk1')->roles()->detach();
        PermissionCache::flush();
        $mayEnter = fn (string $clerk): bool => app(EntryPeople::class)->mayEnter($this->evaluationOf('staff'), EvaluationPart::Hr, $this->user($clerk));

        $this->assertSame([false, true], [$mayEnter('clerk1'), $mayEnter('clerk2')]);
    }

    public function test_a_whole_evaluation_returns_one_part(): void
    {
        $this->complete('hrHead');
        $this->sendBack('gm', 'hrHead', ['hr'])->assertUnprocessable()->assertJsonPath('errors.parts', ['هذا الجزء غير مطلوب في هذا التقييم.']);
        $this->sendBack('gm', 'hrHead', ['manager'])->assertOk()->assertJsonPath('data.status', EvaluationStatus::Entry->value);
    }

    public function test_a_return_names_its_parts_and_reason(): void
    {
        $this->complete('staff');
        $this->sendBack('headA', 'staff', [], '')->assertUnprocessable()->assertJsonValidationErrors(['parts', 'reason']);
        $this->sendBack('headA', 'staff', ['other'])->assertUnprocessable()->assertJsonValidationErrors(['parts.0']);
    }
}
