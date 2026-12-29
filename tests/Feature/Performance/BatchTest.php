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
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceEvaluationVersion;
use App\Modules\Performance\Models\PerformanceEvent;
use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Services\EvaluationRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

/** A holds headA, headA1, staff and staff2; B headB; HR hrHead, headPerf, clerk1 and clerk2. */
class BatchTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    private const A = ['headA', 'headA1', 'staff', 'staff2'];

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

    private function batch(string $unit, string $as = 'gm'): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/cycles/{$this->cycle->id}/batches/{$this->units[$unit]->id}");
    }

    private function approve(string $unit, ?string $stamp = null, string $as = 'gm'): TestResponse
    {
        $stamp ??= $this->batch($unit)->json('data.stamp');
        Sanctum::actingAs($this->user($as));

        return $this->postJson("/api/performance/cycles/{$this->cycle->id}/batches/{$this->units[$unit]->id}/approve", ['stamp' => $stamp]);
    }

    private function published(string $of, string $as): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}");
    }

    public function test_a_batch_waits_for_its_last_evaluation(): void
    {
        foreach (['headA', 'headA1', 'staff'] as $person) {
            $this->toApproval($person);
        }
        $this->complete('staff2');

        $this->batch('a')->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.waiting', 3)->assertJsonPath('data.pending', 1);
        $this->approve('a')->assertUnprocessable()->assertJsonPath('message', 'لم تكتمل هذه الدفعة بعد. بقي 1.');
        $this->assertSame(0, PerformanceEvaluationVersion::query()->count());

        $this->toApproval('staff2');
        Sanctum::actingAs($this->user('gm'));
        $batches = $this->getJson('/api/performance/batches')->assertOk()->json('data');
        $this->assertSame([[$this->units['a']->id, true, 4, 0, 0], [$this->units['hr']->id, false, 0, 4, 0], [$this->units['b']->id, false, 0, 1, 0]],
            array_map(static fn (array $row): array => [$row['division']['id'], $row['ready'], $row['waiting'], $row['pending'], $row['supplementary']], $batches));
        $this->assertSame('الربع الأول 2027', $batches[0]['cycle']['label']);
    }

    public function test_the_batch_shows_each_result(): void
    {
        $this->toApproval('headA', 5);
        $this->toApproval('headA1', 2);
        $this->toApproval('staff', 4);
        $this->toApproval('staff2', 4, [7, 8]);

        $data = $this->batch('a')->json('data');
        $this->assertSame(['1' => 1, '2' => 1, '3' => 0, '4' => 0, '5' => 1], array_map(intval(...), $data['bands']));
        $rows = array_combine(array_map(fn (array $row): ?string => $this->nameOf($row['employee']['id']), $data['evaluations']), $data['evaluations']);
        $this->assertSame(['100.0', 1, true], [$rows['headA']['result'], $rows['headA']['band'], $rows['headA']['will_be_issued']]);
        $this->assertSame(['40.0', 5], [$rows['headA1']['result'], $rows['headA1']['band']]);
        // Verification had ended it as not issued: it is no longer here.
        $this->assertArrayNotHasKey('staff2', $rows);
    }

    public function test_approving_publishes_the_batch(): void
    {
        foreach (self::A as $person) {
            $this->toApproval($person);
        }
        $this->approve('a')->assertOk()->assertJsonPath('message', 'تم اعتماد 4 تقييماً.')->assertJsonPath('data', ['published' => 4, 'not_issued' => 0]);

        foreach (self::A as $person) {
            $version = $this->evaluationOf($person)->versions()->sole();
            $this->assertSame([EvaluationStatus::Published, 1, VersionOrigin::Approval, '80.0', $this->user('gm')->id],
                [$this->statusOf($person), $version->number, $version->origin, $version->result, $version->approved_by]);
        }
        $batches = PerformanceEvent::query()->where('type', PerformanceEventType::Approved)->get()->pluck('data.batch');
        $this->assertSame([4, 1], [$batches->count(), $batches->unique()->count()]);
        $this->assertSame(EvaluationStatus::Entry, $this->statusOf('headB'));
        $this->assertSame(CycleStatus::Entry, $this->cycle->fresh()->status);

        foreach (['headB', 'hrHead', 'headPerf', 'clerk1', 'clerk2'] as $person) {
            $this->toApproval($person);
        }
        $this->approve('b')->assertOk();
        $this->assertSame(CycleStatus::Entry, $this->cycle->fresh()->status);
        $this->approve('hr')->assertOk();
        $this->assertSame(CycleStatus::Completed, $this->cycle->fresh()->status);
    }

    public function test_a_batch_that_changed_must_be_seen_again(): void
    {
        $this->toApproval('headB');
        $seen = $this->batch('b')->json('data.stamp');
        app(EvaluationRoute::class)->returnParts($this->evaluationOf('headB'), $this->user('gm'), [EvaluationPart::Manager], 'راجع الدرجات');
        $this->toApproval('headB', 5);

        $this->approve('b', $seen)->assertUnprocessable()->assertJsonPath('message', 'تغيّرت الدفعة منذ فتحتها. راجعها ثم اعتمدها.');
        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('headB'));
        $this->approve('b', '')->assertUnprocessable()->assertJsonValidationErrors(['stamp']);
        $this->approve('b')->assertOk();
    }

    public function test_a_batch_is_approved_once(): void
    {
        $this->toApproval('headB');
        $stamp = $this->batch('b')->json('data.stamp');
        $this->approve('b', $stamp)->assertOk();
        $this->approve('b', $stamp)->assertUnprocessable()->assertJsonPath('message', 'لا تقييمات بانتظار اعتمادك في هذه الإدارة.');

        $this->assertSame(1, PerformanceEvaluationVersion::query()->count());
    }

    public function test_one_returned_and_the_rest_approved(): void
    {
        foreach (self::A as $person) {
            $this->toApproval($person);
        }
        app(EvaluationRoute::class)->returnParts($this->evaluationOf('staff'), $this->user('gm'), [EvaluationPart::Hr], 'راجع درجة السلوك');

        $this->batch('a')->assertJsonPath('data.ready', true)->assertJsonPath('data.waiting', 3)->assertJsonPath('data.pending', 0);
        $this->approve('a')->assertOk()->assertJsonPath('data.published', 3);
        $this->approve('a', 'x')->assertUnprocessable();

        $this->toApproval('staff');
        $this->batch('a')->assertJsonPath('data.ready', true)->assertJsonPath('data.supplementary', 1)->assertJsonPath('data.evaluations.0.supplementary', true);
        $this->approve('a')->assertOk()->assertJsonPath('data.published', 1);
        $this->assertSame(EvaluationStatus::Published, $this->statusOf('staff'));
    }

    public function test_approval_locks_the_quarters_tasks(): void
    {
        $inside = $this->dueTask($this->people['headB'], '2027-03-20', doneOn: '2027-03-20');
        $after = $this->dueTask($this->people['headB'], '2027-04-10');
        $unissued = $this->dueTask($this->people['staff'], '2027-03-20', doneOn: '2027-03-20');
        $this->toApproval('headB');
        $this->assertNull($inside->fresh()->locked_at);
        $this->approve('b')->assertOk();

        $this->assertNotNull($inside->fresh()->locked_at);
        $this->assertNull($after->fresh()->locked_at);

        $this->toApproval('staff', notAvailable: [7, 8]);
        $this->assertSame(EvaluationStatus::NotIssued, $this->statusOf('staff'));
        $this->assertNull($unissued->fresh()->locked_at);
    }

    public function test_without_hrs_manager_the_batch_closes_what_is_not_issued(): void
    {
        $this->units['hr']->update(['manager_id' => null]);
        $this->complete('headB', notAvailable: [7, 8]);
        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('headB'));

        $this->batch('b')->assertJsonPath('data.evaluations.0.will_be_issued', false);
        $this->approve('b')->assertOk()->assertJsonPath('data', ['published' => 0, 'not_issued' => 1]);
        $headB = $this->evaluationOf('headB');
        $this->assertSame([EvaluationStatus::NotIssued, NotIssuedReason::NotEnoughCriteria, 0], [$headB->status, $headB->not_issued_reason, $headB->versions()->count()]);
        $this->assertSame($this->user('gm')->id, $headB->events->last()->actor_id);
    }

    public function test_only_the_general_manager(): void
    {
        $this->toApproval('headB');
        $stamp = $this->batch('b')->json('data.stamp');
        $administrator = User::factory()->create(['employee_id' => null]);
        $administrator->roles()->attach(Role::where('name', User::SUPER_ADMIN_ROLE)->value('id'));
        PermissionCache::flush();

        foreach ([$this->user('hrHead'), $this->user('headA'), $this->user('headB'), $administrator->fresh()] as $other) {
            Sanctum::actingAs($other);
            $url = "/api/performance/cycles/{$this->cycle->id}/batches/{$this->units['b']->id}";
            $this->getJson('/api/performance/batches')->assertForbidden()->assertJsonPath('message', 'هذه الصفحة للمدير العام.');
            $this->getJson($url)->assertForbidden();
            $this->postJson("{$url}/approve", ['stamp' => $stamp])->assertForbidden();
        }
        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('headB'));
    }

    public function test_a_version_does_not_move(): void
    {
        foreach (self::A as $person) {
            $this->toApproval($person);
        }
        $this->approve('a')->assertOk();
        $before = $this->published('staff', 'gm')->json('data.published');
        $this->assertSame(['approval', 'review', 'verification'], collect($before['detail']['steps'])->keys()->sort()->values()->all());
        $this->assertSame([$this->people['headA']->id, $this->people['hrHead']->id, $this->people['gm']->id],
            [$before['detail']['steps']['review']['id'], $before['detail']['steps']['verification']['id'], $before['detail']['steps']['approval']['id']]);

        PerformanceRuleVersion::query()->update(['rules' => json_encode(['min_weight_share' => 10] + PerformanceRuleVersion::query()->first()->rules()->toArray())]);
        $this->units['a1']->update(['name' => 'اسم آخر', 'manager_id' => null]);
        $this->people['headA1']->update(['first_name' => 'سواه']);
        $this->evaluationOf('staff')->scores()->update(['score' => 1]);

        $this->assertEquals($before, $this->published('staff', 'gm')->json('data.published'));
    }

    public function test_managers_read_the_published_version(): void
    {
        foreach (self::A as $person) {
            $this->toApproval($person);
        }
        $this->approve('a')->assertOk();

        foreach (['headA1', 'headA', 'gm', 'hrHead'] as $person) {
            $this->published('staff', $person)->assertOk()->assertJsonPath('data.work', null)
                ->assertJsonPath('data.published.number', 1)
                ->assertJsonPath('data.published.detail.criteria.1.manager.score', 4)
                ->assertJsonPath('data.published.detail.criteria.1.hr.score', 4);
        }
        foreach (['staff', 'headB', 'clerk1', 'staff2'] as $person) {
            $this->published('staff', $person)->assertForbidden();
        }
        Sanctum::actingAs($this->user('headA1'));
        $rows = $this->getJson('/api/performance/evaluations?view=unit')->assertOk()->json('data');
        $this->assertSame([['80.0', 2], ['80.0', 2]], array_map(static fn (array $row): array => [$row['result'], $row['band']], $rows));
    }

    public function test_a_leaver_is_published_too(): void
    {
        $this->toApproval('headB');
        $this->people['headB']->update(['termination_date' => '2027-04-02']);
        $this->user('headB')->update(['is_active' => false]);
        $this->approve('b')->assertOk()->assertJsonPath('data.published', 1);
    }

    public function test_a_failure_publishes_nothing(): void
    {
        $task = $this->dueTask($this->people['headA'], '2027-03-20', doneOn: '2027-03-20');
        foreach (self::A as $person) {
            $this->toApproval($person);
        }
        $stamp = $this->batch('a')->json('data.stamp');
        $made = 0;
        PerformanceEvaluationVersion::creating(static function () use (&$made): void {
            if (++$made === 3) {
                throw new RuntimeException('انقطع الاتصال');
            }
        });
        $this->approve('a', $stamp)->assertServerError();

        $this->assertSame([3, 0], [$made, PerformanceEvaluationVersion::query()->count()]);
        $this->assertNull($task->fresh()->locked_at);
        $this->assertSame(4, PerformanceEvaluation::query()->where('status', EvaluationStatus::Approval)->count());
    }

    public function test_previous_bands_are_last_quarters(): void
    {
        $this->toApproval('headB', 5);
        $this->approve('b')->assertOk();
        $this->today('2027-07-03');
        $first = $this->cycle;
        $this->cycle = $this->started($this->cycle([], 2027, 2));
        PerformanceEvaluation::query()->where('cycle_id', $first->id)->where('employee_id', '!=', $this->people['headB']->id)->delete();
        $headB = PerformanceEvaluation::query()->where('cycle_id', $this->cycle->id)->where('employee_id', $this->people['headB']->id)->sole();
        $headB->update(['status' => EvaluationStatus::Approval, 'result' => 61.0, 'band' => 3, 'weights_scored' => 100]);

        $data = $this->batch('b')->json('data');
        $this->assertSame([1, 0], [$data['previous_bands']['1'], $data['previous_bands']['3']]);
        $this->assertSame(['61.0', '100.0'], [$data['evaluations'][0]['result'], $data['evaluations'][0]['previous_result']]);
    }

    public function test_a_unit_without_a_batch_is_not_found(): void
    {
        $this->batch('a1')->assertNotFound();
    }

    /** Two batches approved at the same moment each saw the other unfinished: the morning completes what that leaves. */
    public function test_a_cycle_left_open_is_completed_in_the_morning(): void
    {
        $this->publish('staff');
        $this->assertSame(CycleStatus::Entry, $this->cycle->fresh()->status);
        PerformanceEvaluation::query()->update(['status' => EvaluationStatus::Published]);

        $this->artisan('performance:daily')->assertSuccessful();
        $this->assertSame(CycleStatus::Completed, $this->cycle->fresh()->status);
    }
}
