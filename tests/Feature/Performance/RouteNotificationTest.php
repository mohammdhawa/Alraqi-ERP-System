<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Auth\Models\Notification;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceEvaluationVersion;
use App\Modules\Performance\Services\Batches;
use App\Modules\Performance\Services\EvaluationRoute;
use App\Modules\Performance\Services\ImprovementPlans;
use App\Modules\Performance\Services\Reopening;
use App\Modules\Performance\Services\ReviewRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** 2027-04-04 is a Sunday; the week's one day off is Friday. */
class RouteNotificationTest extends TestCase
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
        PerformanceEvaluationVersion::flushEventListeners();
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** @return array<string, array<int, string>> person → bodies */
    private function sent(string $type): array
    {
        $sent = [];
        foreach (array_keys($this->people) as $person) {
            $bodies = Notification::query()->where('user_id', $this->user($person)->id)->where('type', "performance.{$type}")->orderBy('id')->pluck('body')->all();
            if ($bodies !== []) {
                $sent[$person] = $bodies;
            }
        }
        ksort($sent);

        return $sent;
    }

    /** @return array<string, array<int, string>> */
    private function morning(string $date, string $type = 'awaiting_decision'): array
    {
        Notification::query()->delete();
        Carbon::setTestNow(Carbon::parse("{$date} 08:00:00", config('attendance.timezone')));
        $this->artisan('performance:daily')->assertSuccessful();

        return $this->sent($type);
    }

    private function fullName(string $person): string
    {
        return $this->people[$person]->full_name;
    }

    private function approveB(): void
    {
        $batches = app(Batches::class);
        $batches->approve($this->user('gm'), $this->cycle, $this->units['b'], $batches->show($this->user('gm'), $this->cycle, $this->units['b'])['stamp']);
    }

    public function test_one_digest_a_day_whatever_waits(): void
    {
        $this->publish('staff');
        app(ReviewRequests::class)->ask($this->evaluationOf('staff'), $this->user('staff'), 'لا تعكس النتيجة عملي');
        $this->complete('staff2');
        $this->assertSame(['headA' => ['العدد: 2.']], $this->morning('2027-04-04'));
        $this->assertSame(['تقييمات تنتظر قرارك'], Notification::query()->where('type', 'performance.awaiting_decision')->pluck('title')->all());

        $this->assertSame([], $this->morning('2027-04-09'));
        app(EvaluationRoute::class)->pass($this->evaluationOf('staff2'), $this->user('headA'));
        app(ReviewRequests::class)->decide($this->evaluationOf('staff'), $this->user('headA'), false, 'الدرجات في محلها');
        $this->assertSame(['hrHead' => ['العدد: 2.']], $this->morning('2027-04-11'));
    }

    public function test_the_digest_agrees_with_the_lists(): void
    {
        $this->toApproval('headB');
        $this->toApproval('staff');
        foreach (['staff2', 'clerk1', 'headA1'] as $person) {
            $this->complete($person);
        }
        $digest = $this->morning('2027-04-11');

        foreach (array_keys($this->people) as $person) {
            Sanctum::actingAs($this->user($person));
            $waiting = $this->getJson('/api/performance/evaluations?view=awaiting_me')->assertOk()->json('meta.total');
            $batches = $person === 'gm' ? collect($this->getJson('/api/performance/batches')->json('data'))->where('ready', true)->sum('waiting') : 0;
            $this->assertSame($waiting + $batches === 0 ? null : ['العدد: '.($waiting + $batches).'.'], $digest[$person] ?? null, $person);
        }
        $this->assertSame(['gm', 'headA', 'hrHead'], array_keys($digest));
    }

    public function test_returned_tells_who_submitted(): void
    {
        $this->complete('staff');
        app(EvaluationRoute::class)->returnParts($this->evaluationOf('staff'), $this->user('headA'), EvaluationPart::cases(), 'راجع الدرجات');
        $body = "تقييم {$this->fullName('staff')}: راجع الدرجات";
        $this->assertSame(['clerk1' => [$body], 'headA1' => [$body]], $this->sent('returned'));
        $one = Notification::query()->where('type', 'performance.returned')->firstOrFail();
        $this->assertSame(['أُعيد إليك تقييم', 'performance_evaluation', $this->evaluationOf('staff')->id], [$one->title, $one->reference_type, (int) $one->reference_id]);

        // Passed up and entered by the next manager: it goes back to them.
        Notification::query()->delete();
        $this->today('2027-04-20');
        $this->submitPart('staff2', EvaluationPart::Manager, $this->user('headA'));
        $this->submitPart('staff2', EvaluationPart::Hr, $this->user('clerk1'));
        app(EvaluationRoute::class)->returnParts($this->evaluationOf('staff2'), $this->user('hrHead'), [EvaluationPart::Manager], str_repeat('س', 300));
        $this->assertSame(['headA'], array_keys($this->sent('returned')));
        $this->assertSame(200, mb_strlen($this->sent('returned')['headA'][0]));
    }

    public function test_published_carries_no_result(): void
    {
        $this->publish('staff');
        $this->assertSame(['staff' => ['تقييمك عن الربع الأول 2027 متاح الآن.']], $this->sent('published'));
        $one = Notification::query()->where('type', 'performance.published')->sole();
        $this->assertSame(['صدر تقييمك', 'performance_evaluation'], [$one->title, $one->reference_type]);
        $this->assertStringNotContainsString('80', "{$one->title}{$one->body}");

        $this->toApproval('headB');
        $this->people['headB']->update(['termination_date' => '2027-04-02']);
        $this->publish('headB');
        $this->assertArrayNotHasKey('headB', $this->sent('published'));
    }

    public function test_a_new_result_and_a_withdrawn_one_are_told_alike(): void
    {
        $this->publish('headB');
        app(Reopening::class)->reopen($this->evaluationOf('headB'), $this->user('hrHead'), 'تصحيح إجازة');
        Notification::query()->delete();
        $this->toApproval('headB', 5);
        $this->approveB();
        $this->assertSame(['headB' => ['تحدّث تقييمك عن الربع الأول 2027.']], $this->sent('published'));

        app(Reopening::class)->reopen($this->evaluationOf('headB'), $this->user('hrHead'), 'تصحيح إجازة');
        Notification::query()->delete();
        $this->toApproval('headB', notAvailable: [7, 8]);
        $this->approveB();
        $this->assertSame(['headB' => ['تحدّث تقييمك عن الربع الأول 2027.']], $this->sent('published'));

        // Never issued at all: no message.
        $this->toApproval('staff', notAvailable: [7, 8]);
        $this->assertArrayNotHasKey('staff', $this->sent('published'));
    }

    public function test_nothing_is_sent_when_the_batch_fails(): void
    {
        $this->toApproval('headB', 2);
        Notification::query()->delete();
        ImprovementPlan::creating(static fn () => throw new RuntimeException('انقطع الاتصال'));
        try {
            $this->approveB();
            $this->fail('The batch was approved.');
        } catch (RuntimeException) {
        } finally {
            ImprovementPlan::flushEventListeners();
        }

        $this->assertSame([0, 0], [Notification::query()->count(), PerformanceEvaluationVersion::query()->count()]);
        $this->approveB();
        $this->assertSame([['headB'], ['gm']], [array_keys($this->sent('published')), array_keys($this->sent('plan_opened'))]);
    }

    public function test_a_review_tells_its_decider_and_then_the_employee(): void
    {
        $reviews = app(ReviewRequests::class);
        $this->publish('staff');
        Notification::query()->delete();

        $reviews->ask($this->evaluationOf('staff'), $this->user('staff'), 'لا تعكس النتيجة عملي');
        $this->assertSame(['headA' => ["ورد طلب مراجعة تقييم {$this->fullName('staff')}."]], $this->sent('review_requested'));
        $change = ['manager' => [4 => ['score' => 5, 'reason' => 'دليل لم يُؤخذ به']]];
        $reviews->decide($this->evaluationOf('staff'), $this->user('headA'), true, 'الدليل مقنع', $change);
        $reviews->sendBack($this->evaluationOf('staff'), $this->user('hrHead'), 'أرفق الدليل');
        $this->assertSame("أُعيد إليك طلب مراجعة تقييم {$this->fullName('staff')}.", $this->sent('review_requested')['headA'][1]);
        $this->assertSame([], $this->sent('review_decided'));

        $reviews->decide($this->evaluationOf('staff'), $this->user('headA'), true, 'الدليل مقنع', $change);
        $reviews->confirm($this->evaluationOf('staff'), $this->user('hrHead'));
        $this->assertSame([
            'headA1' => ["أُغلق طلب مراجعة تقييم {$this->fullName('staff')}."],
            'staff'  => ['أُغلق طلب مراجعة تقييم الربع الأول 2027.'],
        ], $this->sent('review_decided'));
        $this->assertSame([], $this->sent('published'));
    }

    public function test_an_empty_plan_is_reminded_weekly(): void
    {
        $this->toApproval('staff', 2);
        $this->today('2027-04-25');
        $this->publish('staff');
        $body = "فُتحت خطة تحسين لـ{$this->fullName('staff')}. أضف إليها مهمة واحدة على الأقل.";
        $this->assertSame(['headA1' => [$body]], $this->sent('plan_opened'));

        $days = [];
        foreach (range(26, 45) as $day) {
            $date = Carbon::parse('2027-04-01')->addDays($day - 1)->toDateString();
            if ($this->morning($date, 'plan_opened') !== []) {
                $days[] = $date;
            }
        }
        $this->assertSame(['2027-05-02', '2027-05-09'], $days);

        $this->today('2027-05-10');
        app(ImprovementPlans::class)->addTask(ImprovementPlan::query()->sole(), $this->user('headA1'), ['title' => 'تقرير', 'due_date' => '2027-05-20']);
        $this->assertSame([], $this->morning('2027-05-16', 'plan_opened'));
    }

    public function test_a_weekly_reminder_waits_for_a_working_day(): void
    {
        $this->toApproval('staff', 2);
        $this->today('2027-04-23');
        $this->publish('staff');

        // Opened on a Friday, so every seventh day is one: the Saturday after.
        $this->assertSame([], $this->morning('2027-04-30', 'plan_opened'));
        $this->assertSame(['headA1'], array_keys($this->morning('2027-05-01', 'plan_opened')));
        $this->assertSame([], $this->morning('2027-05-02', 'plan_opened'));
    }

    public function test_a_vacancy_is_settled_before_the_digest(): void
    {
        $this->complete('staff');
        $this->units['a']->update(['manager_id' => null]);

        $this->assertSame(['hrHead' => ['العدد: 1.']], $this->morning('2027-04-04'));
        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff'));
    }

    public function test_the_morning_closes_what_the_dates_close(): void
    {
        $this->publish('staff', 2);
        PerformanceEvaluation::query()->where('status', '!=', EvaluationStatus::Published)->update(['status' => EvaluationStatus::NotIssued, 'not_issued_reason' => NotIssuedReason::NotEnoughDays]);
        $this->assertSame('2027-06-30', ImprovementPlan::query()->sole()->ends_on->toDateString());

        $this->assertSame([], $this->morning('2027-07-04', 'plan_opened'));
        $this->assertSame(2, ImprovementPlan::query()->sole()->status->value);
    }
}
