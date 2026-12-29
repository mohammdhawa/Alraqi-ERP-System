<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Services\EvaluationRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

class MyEvaluationTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    private const KEYS = ['id', 'cycle', 'issued', 'message', 'result', 'band', 'band_label', 'published_at', 'acknowledged_at', 'review'];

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

    private function mine(string $as, string $path = ''): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/me/evaluations{$path}");
    }

    private function acknowledge(string $as, string $of): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->postJson("/api/me/evaluations/{$this->evaluationOf($of)->id}/acknowledge");
    }

    /** @return array<string, int> */
    private function card(string $as): array
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson('/api/me/summary')->assertOk()->json('data.performance');
    }

    public function test_only_the_result_and_band(): void
    {
        $evaluation = $this->publish('staff');
        $list = $this->mine('staff')->assertOk();
        $one = $this->mine('staff', "/{$evaluation->id}")->assertOk();

        $this->assertSame([self::KEYS, self::KEYS], [array_keys($list->json('data.0')), array_keys($one->json('data'))]);
        $this->assertSame($list->json('data.0'), $one->json('data'));
        $one->assertJsonPath('data.cycle.label', 'الربع الأول 2027')->assertJsonPath('data.issued', true)->assertJsonPath('data.message', null)
            ->assertJsonPath('data.result', '80.0')->assertJsonPath('data.band', 2)->assertJsonPath('data.band_label', 'جيد جداً')
            ->assertJsonPath('data.acknowledged_at', null);
        foreach (['score', 'reason', 'note', 'figures', 'weight', 'proposed', 'submitted', 'approved_by'] as $word) {
            $this->assertStringNotContainsString($word, $list->getContent().$one->getContent());
        }
    }

    public function test_nothing_before_publication(): void
    {
        $id = $this->evaluationOf('staff')->id;
        foreach (range(1, 4) as $step) {
            $this->assertSame($step, $this->statusOf('staff')->value);
            $this->mine('staff')->assertOk()->assertJsonPath('data', []);
            $this->mine('staff', "/{$id}")->assertNotFound();
            $this->acknowledge('staff', 'staff')->assertNotFound();
            match ($step) {
                1 => $this->complete('staff'),
                2 => app(EvaluationRoute::class)->pass($this->evaluationOf('staff'), $this->user('headA')),
                3 => app(EvaluationRoute::class)->pass($this->evaluationOf('staff'), $this->user('hrHead')),
                4 => null,
            };
        }
    }

    public function test_not_issued_is_said_without_its_reason(): void
    {
        $this->toApproval('staff', notAvailable: [7, 8]);
        $this->assertSame(EvaluationStatus::NotIssued, $this->statusOf('staff'));

        $row = $this->mine('staff')->assertOk()->json('data.0');
        $this->assertSame([false, 'لم يصدر تقييم عن هذا الربع.'], [$row['issued'], $row['message']]);
        $this->assertSame([null], array_values(array_unique(array_slice($row, 4), SORT_REGULAR)));
        $this->acknowledge('staff', 'staff')->assertUnprocessable()->assertJsonPath('message', 'لم يصدر تقييم عن هذا الربع.');
    }

    public function test_the_result_stands_while_it_is_worked_on_again(): void
    {
        $this->publish('staff');
        $this->evaluationOf('staff')->update(['status' => EvaluationStatus::Entry, 'result' => null, 'band' => null]);

        $this->mine('staff')->assertJsonPath('data.0.result', '80.0')->assertJsonPath('data.0.issued', true);
    }

    public function test_acknowledging_is_recorded_once(): void
    {
        $this->publish('staff');
        $first = $this->acknowledge('staff', 'staff')->assertOk()->assertJsonPath('message', 'تم تسجيل اطلاعك.')->json('data.acknowledged_at');
        $this->assertNotNull($first);
        $this->today('2027-04-09');
        $this->acknowledge('staff', 'staff')->assertOk()->assertJsonPath('data.acknowledged_at', $first);

        $events = $this->evaluationOf('staff')->events->where('type', PerformanceEventType::Acknowledged);
        $this->assertSame([1, $this->user('staff')->id], [$events->count(), $events->first()->actor_id]);
    }

    public function test_anothers_is_not_found(): void
    {
        $id = $this->publish('staff')->id;
        foreach (['performance.evaluations.view', 'performance.evaluations.score'] as $permission) {
            $this->grant($this->user('hrHead'), $permission);
        }

        foreach (['headA', 'headA1', 'hrHead', 'gm'] as $person) {
            $this->mine($person, "/{$id}")->assertNotFound();
            $this->acknowledge($person, 'staff')->assertNotFound();
        }
    }

    public function test_the_home_card(): void
    {
        $none = ['to_enter' => 0, 'manager_to_enter' => 0, 'awaiting_me' => 0, 'batches' => 0, 'empty_plans' => 0, 'unacknowledged' => 0];
        $this->assertSame(['to_enter' => 2, 'manager_to_enter' => 2] + $none, $this->card('headA1'));
        // Neither their own, nor HR's manager's, which المدير العام enters whole.
        // HR's parts are entered on the dashboard: the app counts the managers' alone.
        $this->assertSame(['to_enter' => 7, 'manager_to_enter' => 0] + $none, $this->card('clerk1'));
        $this->assertSame($none, $this->card('staff'));

        $this->complete('staff');
        $this->complete('staff2');
        $this->assertSame(2, $this->card('headA')['awaiting_me']);
        $this->toApproval('headB');
        $this->assertSame([1, 0], [$this->card('gm')['batches'], $this->card('hrHead')['batches']]);

        $this->publish('staff', result: 40.0);
        $this->publish('headB', result: 40.0);
        $this->assertSame([1, 1, 2, 2], array_map(fn (string $person): int => $this->card($person)['empty_plans'], ['headA1', 'headA', 'gm', 'hrHead']));
        $this->assertEquals(['unacknowledged' => 1] + $none, $this->card('staff'));
        $this->people['headB']->update(['termination_date' => '2027-04-02']);
        $this->assertSame(1, $this->card('gm')['empty_plans']);
        $this->acknowledge('staff', 'staff');
        $this->assertSame(0, $this->card('staff')['unacknowledged']);
    }

    public function test_the_card_costs_a_fixed_number_of_queries(): void
    {
        $cost = function (): int {
            $this->card('headA');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->card('headA');

            return count(DB::getQueryLog());
        };

        $this->complete('staff');
        $one = $cost();
        $this->complete('staff2');
        $this->assertSame($one, $cost());
    }
}
