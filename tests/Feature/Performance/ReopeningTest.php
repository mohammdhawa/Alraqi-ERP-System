<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Auth\Models\Notification;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PlanStatus;
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\Batches;
use App\Modules\Performance\Services\EntryPeople;
use App\Modules\Performance\Services\EvaluationRoute;
use App\Modules\Performance\Services\EvaluationSteps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

class ReopeningTest extends TestCase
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

    private function reopen(string $of, string $as = 'hrHead', string $reason = 'صُحّحت بيانات الربع'): TestResponse
    {
        return $this->reopenAs($of, $this->user($as), $reason);
    }

    private function reopenAs(string $of, User $user, string $reason = 'صُحّحت بيانات الربع'): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->postJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}/reopen", ['reason' => $reason]);
    }

    private function seen(string $of, string $as): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}")->assertOk();
    }

    /** @return array<string, mixed> */
    private function mine(string $person): array
    {
        Sanctum::actingAs($this->user($person));

        return $this->getJson('/api/me/evaluations')->assertOk()->json('data');
    }

    /** Through المدير العام's own batch. @return array{published: int, not_issued: int} */
    private function approve(string $unit): array
    {
        $batches = app(Batches::class);

        return $batches->approve($this->user('gm'), $this->cycle, $this->units[$unit], $batches->show($this->user('gm'), $this->cycle, $this->units[$unit])['stamp']);
    }

    /** Everyone else is settled, and the cycle complete. */
    private function only(string $person): void
    {
        PerformanceEvaluation::query()->where('employee_id', '!=', $this->people[$person]->id)
            ->update(['status' => EvaluationStatus::NotIssued, 'not_issued_reason' => NotIssuedReason::NotEnoughDays]);
        $this->cycle->update(['status' => CycleStatus::Completed]);
    }

    public function test_everyone_else_reads_the_last_version(): void
    {
        $this->publish('staff');
        $this->reopen('staff')->assertOk()->assertJsonPath('message', 'أُعيد فتح التقييم.')->assertJsonPath('data.status', EvaluationStatus::Entry->value);

        $staff = $this->evaluationOf('staff');
        $this->assertSame([true, '2027-04-13', null, null, null], [$staff->supplementary, $staff->entry_due_on->toDateString(), $staff->result, $staff->manager_submitted_at, $staff->hr_submitted_at]);
        $this->assertSame(7 + 2, $staff->scores()->count());
        $this->submitPart('staff', EvaluationPart::Manager, $this->user('headA1'), 2);

        foreach (['headA1', 'headA'] as $person) {
            $this->seen('staff', $person)->assertJsonPath('data.published.detail.result', '80.0')->assertJsonPath('data.work', null);
        }
        $this->seen('staff', 'hrHead')->assertJsonPath('data.published.detail.result', '80.0')->assertJsonPath('data.work.criteria.3.manager.score', 2);
        $this->submitPart('staff', EvaluationPart::Hr, $this->user('clerk1'), 2);
        $this->seen('staff', 'gm')->assertJsonPath('data.published.detail.result', '80.0')->assertJsonPath('data.work.result', '40.0');
        $this->seen('staff', 'headA1')->assertJsonPath('data.published.detail.result', '80.0')->assertJsonPath('data.work', null);
        $this->assertSame('80.0', $this->mine('staff')[0]['result']);
        $this->assertStringContainsString('صُحّحت بيانات الربع', json_encode($this->seen('staff', 'hrHead')->json('data.history'), JSON_UNESCAPED_UNICODE));
    }

    public function test_it_ends_as_a_new_version(): void
    {
        $this->publish('staff');
        $this->evaluationOf('staff')->versions()->update(['acknowledged_at' => now()]);
        $this->only('staff');
        $this->reopen('staff')->assertOk();
        $this->assertSame(CycleStatus::Completed, $this->cycle->fresh()->status);

        $this->toApproval('staff', 5);
        $this->assertSame(1, app(Batches::class)->show($this->user('gm'), $this->cycle, $this->units['a'])['supplementary']);
        $this->assertSame(['published' => 1, 'not_issued' => 0], $this->approve('a'));
        $versions = $this->evaluationOf('staff')->versions()->get();
        $this->assertSame([[2, VersionOrigin::Reopening, '100.0', null], [1, VersionOrigin::Approval, '80.0']],
            [[$versions[0]->number, $versions[0]->origin, $versions[0]->result, $versions[0]->acknowledged_at], [$versions[1]->number, $versions[1]->origin, $versions[1]->result]]);
        $this->assertSame(CycleStatus::Completed, $this->cycle->fresh()->status);
        $this->assertSame(['100.0', null], [$this->mine('staff')[0]['result'], $this->mine('staff')[0]['acknowledged_at']]);
    }

    public function test_the_right_to_a_review_is_used_once(): void
    {
        $this->publish('staff');
        $this->only('staff');
        $this->reopen('staff')->assertOk();
        $this->toApproval('staff');
        $this->today('2027-05-20');
        $this->approve('a');

        $this->assertSame([true, '2027-05-27'], [$this->mine('staff')[0]['review']['can_request'], $this->mine('staff')[0]['review']['until']]);
        $this->postJson("/api/me/evaluations/{$this->evaluationOf('staff')->id}/review-request", ['reason' => 'لا تعكس النتيجة عملي'])->assertOk();
        $this->reopen('staff')->assertUnprocessable()->assertJsonPath('message', 'أغلق طلب المراجعة أولاً.');
        $this->assertFalse($this->mine('staff')[0]['review']['can_request']);
    }

    public function test_one_not_issued_is_read_again(): void
    {
        $late = $this->people['late'] = $this->person($this->units['a1'], ['hire_date' => '2027-02-20']);
        $lost = $this->people['lost'] = $this->person(null);
        $off = $this->people['off'] = $this->person($this->units['b'], ['status' => EmployeeStatus::Suspended]);
        PerformanceEvaluation::query()->delete();
        $this->cycle->delete();
        $this->cycle = $this->started();
        $this->assertSame([NotIssuedReason::NotEnoughDays, NotIssuedReason::NoManager, NotIssuedReason::Suspended],
            array_map(fn (string $person): ?NotIssuedReason => $this->evaluationOf($person)->not_issued_reason, ['late', 'lost', 'off']));

        $this->reopen('late')->assertUnprocessable()->assertJsonPath('message', 'ما زال السبب قائماً: أيام العمل أقل من الحد الأدنى.');
        $this->reopen('lost')->assertUnprocessable()->assertJsonPath('message', 'ما زال السبب قائماً: لا مدير له في الهيكل.');
        $this->reopen('off')->assertUnprocessable()->assertJsonPath('message', 'ما زال السبب قائماً: موقوف عن العمل.');
        $this->assertSame(EvaluationStatus::NotIssued, $this->statusOf('late'));

        Employee::query()->whereKey($late->id)->update(['hire_date' => '2027-01-20']);
        Employee::query()->whereKey($lost->id)->update(['department_id' => $this->units['a1']->id]);
        Employee::query()->whereKey($off->id)->update(['status' => EmployeeStatus::Active]);
        foreach (['late', 'lost', 'off'] as $person) {
            $this->reopen($person)->assertOk();
        }

        $again = $this->evaluationOf('late');
        $this->assertSame(['2027-01-20', $this->people['headA1']->id, null], [$again->employed_from->toDateString(), (int) $again->evaluator_id, $again->not_issued_reason]);
        $this->assertGreaterThan(60, (float) $again->work_share);
        $found = $this->evaluationOf('lost');
        $this->assertSame([$this->units['a1']->id, $this->units['a']->id, $this->people['headA1']->id], [(int) $found->department_id, (int) $found->division_id, (int) $found->evaluator_id]);
        // Off the route nothing has changed: no result is out yet.
        $this->assertSame([false, 'لم يصدر تقييم عن هذا الربع.'], [$this->mine('late')[0]['issued'], $this->mine('late')[0]['message']]);
        $this->seen('late', 'headA')->assertJsonPath('data.published', null)->assertJsonPath('data.work', null);
        $this->toApproval('late');
        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('late'));
    }

    public function test_a_published_one_withdrawn_needs_the_general_manager(): void
    {
        $this->publish('staff', result: 40.0);
        $this->assertSame(PlanStatus::Open, ImprovementPlan::query()->sole()->status);
        $this->only('staff');
        $this->reopen('staff')->assertOk();
        $this->complete('staff', notAvailable: [7, 8]);
        app(EvaluationRoute::class)->pass($this->evaluationOf('staff'), $this->user('headA'));
        app(EvaluationRoute::class)->pass($this->evaluationOf('staff'), $this->user('hrHead'));
        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('staff'));
        $this->assertSame('40.0', $this->mine('staff')[0]['result']);

        $this->assertSame(['published' => 0, 'not_issued' => 1], $this->approve('a'));
        $this->assertSame([EvaluationStatus::NotIssued, 1], [$this->statusOf('staff'), $this->evaluationOf('staff')->versions()->count()]);
        $this->assertSame([false, 'لم يصدر تقييم عن هذا الربع.', null], [$this->mine('staff')[0]['issued'], $this->mine('staff')[0]['message'], $this->mine('staff')[0]['result']]);
        $this->assertSame(PlanStatus::Cancelled, ImprovementPlan::query()->sole()->status);

        // What was withdrawn does not come back while it is worked on again.
        $this->reopen('staff')->assertOk();
        $this->assertSame([false, null], [$this->mine('staff')[0]['issued'], $this->mine('staff')[0]['result']]);
        $this->seen('staff', 'hrHead')->assertJsonPath('data.published', null);
        $this->toApproval('staff', 5);
        $this->approve('a');
        $this->assertSame([2, '100.0'], [$this->evaluationOf('staff')->versions()->count(), $this->mine('staff')[0]['result']]);
    }

    public function test_the_employee_cannot_tell(): void
    {
        $this->publish('staff');
        $this->only('staff');
        $before = $this->mine('staff');
        $this->reopen('staff')->assertOk();
        $this->assertSame($before, $this->mine('staff'));

        // Asked meanwhile, it waits for the result that replaces this one.
        $this->postJson("/api/me/evaluations/{$this->evaluationOf('staff')->id}/review-request", ['reason' => 'لا تعكس النتيجة عملي'])
            ->assertOk()->assertJsonPath('message', 'وصل طلبك.')->assertJsonPath('data.review.state', 'open');
        $steps = app(EvaluationSteps::class);
        $told = fn (): int => Notification::query()->where('user_id', $this->user('headA')->id)->where('type', 'performance.review_requested')->count();
        $this->complete('staff', 3);
        $this->assertSame([['review'], 0], [array_values($steps->awaiting($this->user('headA'))), $told()]);
        Sanctum::actingAs($this->user('headA'));
        $this->postJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}/review-request/decide", ['change' => false, 'reason' => 'الدرجات في محلها'])->assertForbidden();

        $this->toApproval('staff');
        $this->approve('a');
        $this->assertSame([['review_request'], 1], [array_values($steps->awaiting($this->user('headA'))), $told()]);
        $this->assertSame(2, $this->evaluationOf('staff')->reviewRequest->version->number);
        $this->assertSame(['60.0', 'open'], [$this->mine('staff')[0]['result'], $this->mine('staff')[0]['review']['state']]);
    }

    public function test_a_request_nobody_looked_at_goes_with_the_result(): void
    {
        $this->publish('staff');
        $this->only('staff');
        $this->reopen('staff')->assertOk();
        Sanctum::actingAs($this->user('staff'));
        $this->postJson("/api/me/evaluations/{$this->evaluationOf('staff')->id}/review-request", ['reason' => 'لا تعكس النتيجة عملي'])->assertOk();
        $this->toApproval('staff', notAvailable: [7, 8]);
        $this->approve('a');
        $this->assertNull($this->evaluationOf('staff')->reviewRequest);

        // The next result may still be asked about.
        $this->reopen('staff')->assertOk();
        $this->toApproval('staff', 5);
        $this->approve('a');
        $this->assertTrue($this->mine('staff')[0]['review']['can_request']);
    }

    public function test_a_withdrawn_result_is_not_read_from_its_review(): void
    {
        $this->publish('staff');
        $url = "/api/performance/evaluations/{$this->evaluationOf('staff')->id}/review-request";
        Sanctum::actingAs($this->user('staff'));
        $this->postJson("/api/me/evaluations/{$this->evaluationOf('staff')->id}/review-request", ['reason' => 'لا تعكس النتيجة عملي'])->assertOk();
        Sanctum::actingAs($this->user('headA'));
        $this->postJson("{$url}/decide", ['change' => true, 'reason' => 'الدليل مقنع', 'scores' => ['manager' => ['4' => ['score' => 5, 'reason' => 'محضر التسليم']]]])->assertOk();
        Sanctum::actingAs($this->user('hrHead'));
        $this->postJson("{$url}/confirm")->assertOk();
        $this->assertGreaterThan(80, (float) $this->seen('staff', 'headA1')->json('data.review_request.result'));

        $this->only('staff');
        $this->reopen('staff')->assertOk();
        $this->toApproval('staff', notAvailable: [7, 8]);
        $this->approve('a');
        foreach (['headA1', 'hrHead', 'gm'] as $person) {
            $this->seen('staff', $person)->assertJsonPath('data.published', null)->assertJsonPath('data.review_request', null);
        }
    }

    public function test_the_work_leaves_no_trace_in_what_managers_read(): void
    {
        $this->publish('staff');
        $read = fn (string $as): array => array_intersect_key($this->seen('staff', $as)->json('data'), ['parts' => 1, 'history' => 1, 'published' => 1]);
        $before = $read('headA1');

        $this->today('2027-04-06');
        $this->reopen('staff')->assertOk();
        $this->complete('staff', 2);
        app(EvaluationRoute::class)->pass($this->evaluationOf('staff'), $this->user('headA'));
        app(EvaluationRoute::class)->returnParts($this->evaluationOf('staff'), $this->user('hrHead'), [EvaluationPart::Hr], 'درجة الدوام 2 لا تطابق السجل');
        $this->complete('staff', 2);

        $this->assertSame($before, $read('headA1'));
        $this->assertStringContainsString('لا تطابق السجل', json_encode($read('hrHead')['history'], JSON_UNESCAPED_UNICODE));
    }

    public function test_one_who_became_general_manager_keeps_their_result(): void
    {
        $this->publish('headB');
        $this->only('headB');
        $scores = fn (): array => $this->evaluationOf('headB')->scores()->get()->map->only(['criterion', 'part', 'score', 'reason', 'figures', 'entered_by'])->all();
        $approved = $scores();
        $this->reopen('headB')->assertOk();
        $this->submitPart('headB', EvaluationPart::Manager, $this->user('gm'), 1);
        $this->units['b']->update(['manager_id' => null]);
        $this->units['ga']->update(['manager_id' => $this->people['headB']->id]);
        $before = Notification::query()->count();
        $this->artisan('performance:daily')->assertSuccessful();

        $headB = $this->evaluationOf('headB');
        $this->assertSame([EvaluationStatus::Published, '80.0', 1, $approved], [$headB->status, $headB->result, $headB->versions()->whereNull('withdrawn_at')->count(), $scores()]);
        $this->assertTrue($headB->isSubmitted(EvaluationPart::Manager) && $headB->isSubmitted(EvaluationPart::Hr));
        $this->assertSame([true, '80.0'], [$this->mine('headB')[0]['issued'], $this->mine('headB')[0]['result']]);
        $this->assertSame($before, Notification::query()->where('type', '!=', 'performance.awaiting_decision')->count());
        $this->assertStringContainsString('انتهت إعادة الفتح', json_encode($this->seen('headB', 'hrHead')->json('data.history'), JSON_UNESCAPED_UNICODE));
    }

    public function test_who_reopens(): void
    {
        foreach (['staff', 'hrHead'] as $person) {
            $this->publish($person);
        }
        $administrator = User::factory()->create(['employee_id' => null]);
        $administrator->roles()->attach(Role::where('name', User::SUPER_ADMIN_ROLE)->value('id'));
        PermissionCache::flush();

        foreach (['gm', 'headA', 'headA1', 'staff', 'clerk1', 'headPerf'] as $person) {
            $this->reopen('staff', $person)->assertForbidden();
        }
        $this->reopenAs('staff', $administrator->fresh())->assertForbidden();
        $this->reopen('hrHead', 'hrHead')->assertForbidden();
        $this->seen('staff', 'hrHead')->assertJsonPath('data.can.reopen', true);
        $this->seen('staff', 'gm')->assertJsonPath('data.can.reopen', false);
        $this->seen('hrHead', 'gm')->assertJsonPath('data.can.reopen', true);
        $this->reopen('hrHead', 'gm')->assertOk();

        $this->reopen('staff', reason: '')->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->units['hr']->update(['manager_id' => null]);
        $this->reopen('staff', 'gm')->assertOk();
        $this->reopen('staff', 'gm')->assertUnprocessable()->assertJsonPath('message', 'هذا التقييم ما زال في مساره.');
        $this->seen('staff', 'gm')->assertJsonPath('data.can.reopen', false);
    }

    public function test_one_published_keeps_its_evaluator_and_rereads_its_days(): void
    {
        $this->publish('staff');
        Employee::query()->whereKey($this->people['staff']->id)->update(['hire_date' => '2027-01-20', 'department_id' => $this->units['b']->id]);
        $this->reopen('staff')->assertOk();

        $staff = $this->evaluationOf('staff');
        $this->assertSame([$this->units['a1']->id, $this->people['headA1']->id, '2027-01-20'], [(int) $staff->department_id, (int) $staff->evaluator_id, $staff->employed_from->toDateString()]);
    }

    public function test_a_late_reopened_part_passes_up(): void
    {
        $this->publish('staff');
        $this->only('staff');
        $this->today('2027-05-01');
        $this->reopen('staff')->assertOk();
        $this->assertSame('2027-05-11', $this->evaluationOf('staff')->entry_due_on->toDateString());
        $mayEnter = fn (string $person): bool => app(EntryPeople::class)->mayEnter($this->evaluationOf('staff'), EvaluationPart::Manager, $this->user($person));
        $this->assertSame([true, false], [$mayEnter('headA1'), $mayEnter('headA')]);

        $this->today('2027-05-12');
        $this->assertSame([true, true], [$mayEnter('headA1'), $mayEnter('headA')]);
        $this->artisan('performance:daily')->assertSuccessful();
        $this->assertSame(1, Notification::query()->where('user_id', $this->user('headA')->id)->where('type', 'performance.entry_passed_up')->count());
    }
}
