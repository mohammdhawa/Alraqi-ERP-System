<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PlanStatus;
use App\Modules\Performance\Enums\ReviewState;
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Models\ReviewRequest;
use App\Modules\Performance\Services\EvaluationSteps;
use App\Modules\Performance\Services\ReviewRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** Weights scored: 01 15 · 02 10 · 04 15 · 05 10 · 06 5 · 07 5 · 08 10; 03 has no tasks. All fours make 80.0. */
class ReviewRequestTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    private const REASON = 'أرى أن درجة الجودة لا تعكس عملي هذا الربع.';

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

    private function ask(string $person): TestResponse
    {
        Sanctum::actingAs($this->user($person));

        return $this->postJson("/api/me/evaluations/{$this->evaluationOf($person)->id}/review-request", ['reason' => self::REASON]);
    }

    /** @param  array<string, mixed>  $input */
    private function act(string $of, string $as, string $act, array $input = []): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->postJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}/review-request/{$act}", $input);
    }

    /** @param  array<string, array<int, int>>  $scores  part → criterion → score */
    private function change(string $of, string $as, array $scores): TestResponse
    {
        $given = array_map(static fn (array $part): array => array_map(static fn (int $score): array => ['score' => $score, 'reason' => 'دليل لم يُؤخذ به'], $part), $scores);

        return $this->act($of, $as, 'decide', ['change' => true, 'reason' => 'الدليل مقنع', 'scores' => $given]);
    }

    private function uphold(string $of, string $as): TestResponse
    {
        return $this->act($of, $as, 'decide', ['change' => false, 'reason' => 'الدرجات في محلها']);
    }

    /** @return array<string, mixed> */
    private function mine(string $person): array
    {
        Sanctum::actingAs($this->user($person));

        return $this->getJson('/api/me/evaluations')->assertOk()->json('data.0');
    }

    private function stateOf(string $person): ReviewState
    {
        return ReviewRequest::query()->where('evaluation_id', $this->evaluationOf($person)->id)->sole()->state;
    }

    public function test_asking_within_the_days_and_once(): void
    {
        foreach (['staff', 'staff2'] as $person) {
            $this->toApproval($person);
        }
        $this->today('2027-04-25');
        foreach (['staff', 'staff2'] as $person) {
            $this->publish($person);
        }
        $this->assertSame(['can_request' => true, 'until' => '2027-05-02', 'state' => null, 'changed' => null], $this->mine('staff')['review']);

        $this->today('2027-05-02');
        $this->ask('staff')->assertOk()->assertJsonPath('message', 'وصل طلبك.')
            ->assertJsonPath('data.review', ['can_request' => false, 'until' => '2027-05-02', 'state' => 'open', 'changed' => null]);
        $this->ask('staff')->assertUnprocessable()->assertJsonPath('message', 'طلبت مراجعة هذا التقييم من قبل.');

        $this->today('2027-05-03');
        $this->assertFalse($this->mine('staff2')['review']['can_request']);
        $this->ask('staff2')->assertUnprocessable()->assertJsonPath('message', 'انتهت مهلة طلب المراجعة.');

        $this->change('staff', 'headA', ['manager' => [4 => 5]])->assertOk();
        $this->act('staff', 'hrHead', 'confirm')->assertOk();
        $this->ask('staff')->assertUnprocessable()->assertJsonPath('message', 'طلبت مراجعة هذا التقييم من قبل.');
    }

    public function test_asking_needs_a_reason_and_a_result(): void
    {
        $evaluation = $this->publish('staff');
        Sanctum::actingAs($this->user('staff'));
        $url = "/api/me/evaluations/{$evaluation->id}/review-request";
        $this->postJson($url, ['reason' => 'قصير'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        Sanctum::actingAs($this->user('headA'));
        $this->postJson($url, ['reason' => self::REASON])->assertNotFound();

        $this->toApproval('staff2', notAvailable: [7, 8]);
        $this->ask('staff2')->assertUnprocessable()->assertJsonPath('message', 'لم يصدر تقييم عن هذا الربع.');
        $this->assertSame(0, ReviewRequest::query()->count());
    }

    public function test_an_upheld_result(): void
    {
        $this->publish('staff');
        $this->ask('staff')->assertOk();
        Sanctum::actingAs($this->user('headA'));
        $this->getJson('/api/performance/evaluations?view=awaiting_me')->assertJsonPath('data.0.step', 'review_request');
        $this->getJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}")->assertOk()->assertJsonPath('data.can.decide_review', true)
            ->assertJsonPath('data.review_request.reason', self::REASON)->assertJsonPath('data.review_request.state', ReviewState::Deciding->value);

        $this->uphold('staff', 'headA')->assertOk()->assertJsonPath('message', 'تم تسجيل القرار.')
            ->assertJsonPath('data', ['state' => ReviewState::Confirming->value, 'changed' => false, 'result' => '80.0', 'band' => 2]);
        $this->assertSame('open', $this->mine('staff')['review']['state']);
        Sanctum::actingAs($this->user('hrHead'));
        $this->getJson('/api/performance/evaluations?view=awaiting_me')->assertJsonPath('data.0.step', 'review_confirm');

        $this->act('staff', 'hrHead', 'confirm')->assertOk()->assertJsonPath('message', 'تم إغلاق الطلب.');
        $this->assertSame([false, 'closed', false], [$this->mine('staff')['review']['can_request'], $this->mine('staff')['review']['state'], $this->mine('staff')['review']['changed']]);
        $this->assertSame(1, $this->evaluationOf('staff')->versions()->count());
    }

    public function test_a_changed_result_makes_a_version(): void
    {
        $this->publish('staff');
        Sanctum::actingAs($this->user('staff'));
        $this->postJson("/api/me/evaluations/{$this->evaluationOf('staff')->id}/acknowledge")->assertOk();
        $this->ask('staff')->assertOk();

        // (15×5 + 5×5 + 50×4) / (70×5) = 85.7
        $this->change('staff', 'headA', ['manager' => [4 => 5], 'hr' => [6 => 5]])->assertOk()
            ->assertJsonPath('data', ['state' => ReviewState::Confirming->value, 'changed' => true, 'result' => '85.7', 'band' => 2]);
        $this->assertSame(['80.0', null], [$this->mine('staff')['result'], $this->mine('staff')['review']['changed']]);
        $this->assertSame(1, $this->evaluationOf('staff')->versions()->count());

        $this->act('staff', 'hrHead', 'confirm')->assertOk();
        [$second, $first] = $this->evaluationOf('staff')->versions()->get()->all();
        $this->assertSame([2, VersionOrigin::Review, '85.7', null], [$second->number, $second->origin, $second->result, $second->acknowledged_at]);
        $this->assertSame([1, '80.0', 4], [$first->number, $first->result, $first->snapshot['criteria'][3]['manager']['score']]);
        $this->assertNotNull($first->acknowledged_at);

        $quality = $second->snapshot['criteria'][3]['manager'];
        $this->assertSame([5, 'دليل لم يُؤخذ به', $this->people['headA']->id], [$quality['score'], $quality['reason'], $quality['entered_by']['id']]);
        $mine = $this->mine('staff');
        $this->assertSame(['85.7', null, 'closed', true], [$mine['result'], $mine['acknowledged_at'], $mine['review']['state'], $mine['review']['changed']]);
        $this->assertSame(EvaluationStatus::Published, $this->statusOf('staff'));
    }

    public function test_it_never_lowers_the_result(): void
    {
        $this->publish('staff');
        $this->ask('staff')->assertOk();

        $this->change('staff', 'headA', ['manager' => [7 => 5, 5 => 3]])->assertUnprocessable()->assertJsonPath('message', 'طلب المراجعة لا يخفض النتيجة.');
        $this->change('staff', 'headA', ['manager' => [4 => 4]])->assertUnprocessable()->assertJsonPath('message', 'لم تتغيّر أي درجة.');
        $this->act('staff', 'headA', 'decide', ['change' => true, 'reason' => 'الدليل مقنع'])->assertUnprocessable()->assertJsonPath('message', 'لم تتغيّر أي درجة.');
        $this->act('staff', 'headA', 'decide', ['change' => true, 'reason' => 'الدليل مقنع', 'scores' => ['manager' => [4 => ['score' => 5]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['scores.manager.4.reason']);
        $this->change('staff', 'headA', ['hr' => [4 => 5]])->assertUnprocessable()->assertJsonValidationErrors(['scores.hr.4']);
        $this->assertSame(ReviewState::Deciding, $this->stateOf('staff'));

        $this->change('staff', 'headA', ['manager' => [4 => 5], 'hr' => [1 => 3]])->assertOk()->assertJsonPath('data.result', '80.0')->assertJsonPath('data.changed', true);
    }

    public function test_not_available_may_be_scored_and_not_the_reverse(): void
    {
        $this->complete('staff', notAvailable: [8]);
        $this->publish('staff');
        $this->ask('staff')->assertOk();

        $this->change('staff', 'headA', ['manager' => [3 => 5]])->assertUnprocessable()
            ->assertJsonPath('errors', ['scores.manager.3' => ['لا درجة لهذا المعيار: المهام أقل من الحد.']]);
        $this->act('staff', 'headA', 'decide', ['change' => true, 'reason' => 'الدليل مقنع', 'scores' => ['manager' => [4 => ['not_available' => true, 'reason' => 'لا ينطبق']]]])
            ->assertUnprocessable();
        $this->change('staff', 'headA', ['manager' => [8 => 3]])->assertUnprocessable();
        $this->change('staff', 'headA', ['manager' => [8 => 5]])->assertOk()->assertJsonPath('data.result', '82.9');
        $this->act('staff', 'hrHead', 'confirm')->assertOk();
        $this->assertSame(70, $this->evaluationOf('staff')->weights_scored);
    }

    public function test_sent_back_and_decided_again(): void
    {
        $this->publish('staff');
        $this->ask('staff')->assertOk();
        $this->change('staff', 'headA', ['manager' => [4 => 5]])->assertOk();

        $this->act('staff', 'hrHead', 'send-back')->assertUnprocessable()->assertJsonValidationErrors(['note']);
        $this->act('staff', 'hrHead', 'send-back', ['note' => 'أرفق ما استندت إليه'])->assertOk()->assertJsonPath('message', 'أُعيد الطلب.');
        $this->assertSame(ReviewState::Deciding, $this->stateOf('staff'));
        Sanctum::actingAs($this->user('headA'));
        $this->getJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}")->assertJsonPath('data.review_request.sent_back_note', 'أرفق ما استندت إليه');

        $this->uphold('staff', 'headA')->assertOk();
        $this->act('staff', 'hrHead', 'confirm')->assertOk();
        $this->assertSame([1, '80.0'], [$this->evaluationOf('staff')->versions()->count(), $this->evaluationOf('staff')->result]);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function deciders(): array
    {
        return [
            'an employee of a section'          => ['staff', 'headA', true],
            'a head of section'                 => ['headA1', 'gm', true],
            'a head of division'                => ['headA', 'gm', true],
            'HR’s manager decides and confirms' => ['clerk1', 'hrHead', false],
            'HR’s manager had submitted it'     => ['headPerf', 'gm', false],
            'HR’s manager asks'                 => ['hrHead', 'gm', false],
        ];
    }

    #[DataProvider('deciders')]
    public function test_who_decides_and_whether_one_is_enough(string $person, string $decider, bool $confirmed): void
    {
        $this->publish($person);
        $this->ask($person)->assertOk();
        $evaluation = $this->evaluationOf($person);
        $this->assertSame($decider, $this->nameOf(app(EvaluationSteps::class)->reviewDeciders(collect([$evaluation]))[$evaluation->id]));

        $this->uphold($person, $decider)->assertOk();
        $this->assertSame($confirmed ? ReviewState::Confirming : ReviewState::Closed, $this->stateOf($person));
    }

    public function test_only_the_decider_then_hrs_manager(): void
    {
        $this->publish('staff');
        $this->act('staff', 'headA', 'confirm')->assertForbidden();
        $this->ask('staff')->assertOk();

        foreach (['staff', 'headA1', 'gm', 'hrHead', 'clerk1', 'headB'] as $person) {
            $this->uphold('staff', $person)->assertForbidden()->assertJsonPath('message', 'هذا التقييم لا ينتظر قرارك.');
        }
        $this->act('staff', 'hrHead', 'confirm')->assertForbidden();
        $this->uphold('staff', 'headA')->assertOk();
        foreach (['staff', 'headA', 'gm', 'clerk1'] as $person) {
            $this->act('staff', $person, 'confirm')->assertForbidden();
            $this->act('staff', $person, 'send-back', ['note' => 'أرفق ما استندت إليه'])->assertForbidden();
        }
        $this->uphold('staff', 'headA')->assertForbidden();
    }

    public function test_a_vacant_post_strands_no_request(): void
    {
        $this->publish('staff');
        $this->ask('staff')->assertOk();
        $this->change('staff', 'headA', ['manager' => [4 => 5]])->assertOk();
        $this->assertSame(0, app(ReviewRequests::class)->settleAll());

        $this->units['hr']->update(['manager_id' => null]);
        $this->assertSame(1, app(ReviewRequests::class)->settleAll());
        $this->assertSame([ReviewState::Closed, '84.3'], [$this->stateOf('staff'), $this->evaluationOf('staff')->versions()->first()->result]);
    }

    public function test_a_result_lifted_to_fifty_cancels_its_plan(): void
    {
        $this->publish('staff', 2);
        $this->assertSame(PlanStatus::Open, ImprovementPlan::query()->sole()->status);
        $this->ask('staff')->assertOk();
        $this->change('staff', 'headA', ['manager' => [4 => 5, 5 => 5]])->assertOk();
        $this->assertSame(PlanStatus::Open, ImprovementPlan::query()->sole()->status);

        $this->act('staff', 'hrHead', 'confirm')->assertOk();
        $this->assertSame(PlanStatus::Cancelled, ImprovementPlan::query()->sole()->status);
    }

    public function test_the_employee_sees_no_reasons(): void
    {
        $this->publish('staff');
        $this->ask('staff')->assertOk();
        $this->change('staff', 'headA', ['manager' => [4 => 5]])->assertOk();
        $this->act('staff', 'hrHead', 'confirm')->assertOk();

        $this->assertSame(['can_request', 'until', 'state', 'changed'], array_keys($this->mine('staff')['review']));
        $this->assertStringNotContainsString('الدليل مقنع', json_encode($this->mine('staff'), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('reason', json_encode($this->mine('staff')));

        // Whoever else opens it sees the request whole, after it closed too.
        Sanctum::actingAs($this->user('headA1'));
        $request = $this->getJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}")->assertOk()->json('data.review_request');
        $this->assertSame([ReviewState::Closed->value, true, 'الدليل مقنع', $this->people['headA']->id, '84.3'],
            [$request['state'], $request['changed'], $request['decision_reason'], $request['decided_by']['id'], $request['result']]);
        // Equal, not same: MySQL 8 keeps a JSON object's keys in its own order.
        $this->assertEquals([['part' => 'manager', 'criterion' => 4, 'was' => 4, 'score' => 5, 'reason' => 'دليل لم يُؤخذ به']], $request['decided_scores']);
    }
}
