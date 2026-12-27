<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Services\EntryService;
use App\Modules\Performance\Services\EvaluationRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

class EvaluationReadTest extends TestCase
{
    use RefreshDatabase;
    use RouteFixtures;

    private const VIEW = 'performance.evaluations.view';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRoute();
        // Two of HR's readers, who manage nobody and score nothing.
        $this->people['viewA'] = $this->person($this->units['hr']);
        $this->people['viewB'] = $this->person($this->units['hr']);
        $this->grant($this->user('viewA'), self::VIEW, $this->units['a']);
        $this->grant($this->user('viewB'), self::VIEW, $this->units['b']);
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function open(string $as, string $of): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/evaluations/{$this->evaluationOf($of)->id}");
    }

    /** @return array<int, string> */
    private function openedBy(string $of): array
    {
        return array_values(array_filter(array_keys($this->people), fn (string $person): bool => $this->open($person, $of)->isOk()));
    }

    /** @return array<int, string> */
    private function names(TestResponse $response): array
    {
        return array_map(fn (array $row): ?string => $this->nameOf($row['employee']['id']), $response->assertOk()->json('data'));
    }

    private function list(string $as, string $query): TestResponse
    {
        Sanctum::actingAs($this->user($as));

        return $this->getJson("/api/performance/evaluations?{$query}");
    }

    public function test_who_opens_it_at_each_status(): void
    {
        $this->submitPart('staff', EvaluationPart::Hr, $this->user('clerk1'));
        $this->assertSame(['gm', 'hrHead', 'viewA'], $this->openedBy('staff'));

        $this->complete('staff');
        $this->assertSame(['gm', 'headA', 'hrHead', 'viewA'], $this->openedBy('staff'));

        $staff = $this->evaluationOf('staff');
        app(EvaluationRoute::class)->pass($staff, $this->user('headA'));
        $this->assertSame(['gm', 'hrHead', 'viewA'], $this->openedBy('staff'));
        app(EvaluationRoute::class)->pass($staff, $this->user('hrHead'));
        $this->assertSame(['gm', 'hrHead', 'viewA'], $this->openedBy('staff'));

        $staff->refresh()->update(['status' => EvaluationStatus::NotIssued, 'not_issued_reason' => NotIssuedReason::NotEnoughCriteria]);
        $this->assertSame(['gm', 'headA', 'headA1', 'hrHead', 'viewA'], $this->openedBy('staff'));
        $this->open('headA1', 'staff')->assertJsonPath('data.work', null)
            ->assertJsonPath('data.not_issued_reason', ['value' => NotIssuedReason::NotEnoughCriteria->value, 'label' => 'المعايير المُقيَّمة أقل من الحد الأدنى']);
        $this->assertNotNull($this->open('hrHead', 'staff')->json('data.work'));
    }

    public function test_the_reviewer_sees_both_parts(): void
    {
        $this->complete('staff', scores: [2 => 3, 4 => 5]);

        $data = $this->open('headA', 'staff')->assertOk()->json('data');
        $this->assertSame(['staff', EvaluationStatus::Review->value, false, null], [$this->nameOf($data['employee']['id']), $data['status'], $data['withheld'], $data['published']]);
        $this->assertSame([true, true], [$data['parts']['manager']['submitted'], $data['parts']['hr']['submitted']]);
        $this->assertSame($this->people['headA1']->id, $data['parts']['manager']['submitted_by']['id']);

        $work = $data['work'];
        $this->assertSame(range(1, 8), array_column($work['criteria'], 'criterion'));
        $conduct = $work['criteria'][1];
        $this->assertSame([3, 3, 'سبب الدرجة'], [$conduct['manager']['score'], $conduct['hr']['score'], $conduct['hr']['reason']]);
        $this->assertSame([null, 4, 1], [$work['criteria'][0]['manager'], $work['criteria'][0]['hr']['score'], $work['criteria'][0]['hr']['proposed']]);
        $this->assertSame([5, null], [$work['criteria'][3]['manager']['score'], $work['criteria'][3]['hr']]);
        $this->assertSame([70, 'جيد جداً'], [$work['weights_scored'], $work['band_label']]);
        $this->assertSame($this->people['headA1']->id, $work['evaluator']['id']);
        $this->assertSame(60, $work['rules']['min_weight_share']);
        $this->assertSame(['pass' => true, 'pass_needs_reason' => false, 'return' => true, 'reopen' => false, 'decide_review' => false, 'confirm_review' => false], $data['can']);
        $this->assertArrayHasKey('2', $data['evidence']);
    }

    public function test_entry_shows_no_score_to_whoever_may_enter(): void
    {
        $this->submitPart('staff', EvaluationPart::Hr, $this->user('clerk1'), scores: [6 => 2]);
        $this->grant($this->user('headA'), self::VIEW);
        $this->grant($this->user('clerk2'), self::VIEW);

        foreach (['gm', 'headA', 'clerk2'] as $person) {
            $response = $this->open($person, 'staff')->assertOk()->assertJsonPath('data.withheld', true)
                ->assertJsonPath('data.work', null)->assertJsonPath('data.notes', [])->assertJsonPath('data.history', [])
                ->assertJsonPath('data.parts.hr.submitted', true);
            $this->assertStringNotContainsString('سبب الدرجة', json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }
        foreach (['viewA', 'hrHead'] as $person) {
            $this->open($person, 'staff')->assertOk()->assertJsonPath('data.withheld', false)->assertJsonPath('data.work.criteria.5.hr.score', 2);
        }
        // Their own evaluators come under the same rule.
        $this->submitPart('headPerf', EvaluationPart::Hr, $this->user('clerk1'));
        $this->open('hrHead', 'headPerf')->assertJsonPath('data.withheld', true);
    }

    public function test_a_draft_is_shown_to_nobody_else(): void
    {
        app(EntryService::class)->draft($this->evaluationOf('staff'), EvaluationPart::Manager, $this->user('headA1'), ['scores' => [4 => ['score' => 2, 'reason' => 'مسودة']]]);

        $response = $this->open('hrHead', 'staff')->assertOk()
            ->assertJsonPath('data.parts.manager.submitted', false)
            ->assertJsonPath('data.work.criteria.3.manager', null);
        $this->assertStringNotContainsString('مسودة', json_encode($response->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_nobody_opens_their_own(): void
    {
        foreach (['headA', 'headA1', 'staff', 'staff2', 'headB', 'hrHead', 'headPerf', 'clerk1', 'clerk2'] as $person) {
            $this->complete($person);
            $this->grant($this->user($person), self::VIEW);
        }
        foreach (['headA', 'headA1', 'staff', 'hrHead', 'headPerf', 'clerk1'] as $person) {
            $this->open($person, $person)->assertForbidden();
            foreach (['view=unit', 'view=awaiting_me'] as $query) {
                $this->assertNotContains($person, $this->names($this->list($person, "{$query}&per_page=50")));
            }
        }
    }

    public function test_the_administrator_opens_but_decides_nothing(): void
    {
        $this->complete('staff');
        $administrator = User::factory()->create(['employee_id' => null]);
        $administrator->roles()->attach(Role::where('name', User::SUPER_ADMIN_ROLE)->value('id'));
        PermissionCache::flush();
        Sanctum::actingAs($administrator->fresh());

        $this->assertNotContains(true, $this->getJson("/api/performance/evaluations/{$this->evaluationOf('staff')->id}")->assertOk()->json('data.can'));
        $this->getJson('/api/performance/evaluations?view=awaiting_me')->assertOk()->assertJsonPath('data', []);
    }

    public function test_the_verifier_sees_what_moved(): void
    {
        $this->attend($this->people['staff'], ['2027-01-04']);
        $this->complete('staff');
        $this->assertSame([], $this->open('headA', 'staff')->json('data.moved'));
        app(EvaluationRoute::class)->pass($this->evaluationOf('staff'), $this->user('headA'));
        $this->assertSame([], $this->open('hrHead', 'staff')->json('data.moved'));

        AttendanceRecord::query()->whereDate('shift_date', '2027-01-05')->delete();
        $moved = $this->open('hrHead', 'staff')->assertJsonPath('data.work.criteria.0.hr.proposed', 4)->json('data.moved');
        $this->assertSame([[1, 3, 2]], array_map(static fn (array $row): array => [$row['criterion'], $row['proposed'], $row['figures']['absences']], $moved));
        $this->assertSame([], $this->open('viewA', 'staff')->json('data.moved'));
    }

    public function test_history_holds_reasons_and_no_scores(): void
    {
        $this->complete('staff');
        app(EvaluationRoute::class)->returnParts($this->evaluationOf('staff'), $this->user('headA'), [EvaluationPart::Manager], 'راجع درجة الجودة');

        $history = $this->open('viewA', 'staff')->json('data.history');
        $this->assertSame(['type', 'label', 'by', 'at', 'reason'], array_keys($history[0]));
        $this->assertSame(['رفع جزء من التقييم', 'رفع جزء من التقييم', 'إعادة التقييم'], array_column($history, 'label'));
        $this->assertSame([null, null, 'راجع درجة الجودة'], array_column($history, 'reason'));
        $this->assertSame($this->people['headA']->id, $history[2]['by']['id']);
    }

    public function test_awaiting_me_follows_the_steps(): void
    {
        $this->complete('staff');
        $this->complete('staff2');
        $rows = $this->list('headA', 'view=awaiting_me');
        $this->assertSame(['staff', 'staff2'], $this->names($rows));
        $this->assertSame(['review', '80.0', 2], [$rows->json('data.0.step'), $rows->json('data.0.result'), $rows->json('data.0.band')]);
        $this->assertSame([], $this->names($this->list('hrHead', 'view=awaiting_me')));

        app(EvaluationRoute::class)->pass($this->evaluationOf('staff'), $this->user('headA'));
        $this->assertSame(['staff2'], $this->names($this->list('headA', 'view=awaiting_me')));
        $this->assertSame(['verification'], array_column($this->list('hrHead', 'view=awaiting_me')->json('data'), 'step'));

        // The review began on 04-03 and has five days.
        $this->today('2027-04-09');
        $late = $this->list('hrHead', 'view=awaiting_me');
        $this->assertEqualsCanonicalizing([['staff', 'verification'], ['staff2', 'late_review']],
            array_map(fn (array $row): array => [$this->nameOf($row['employee']['id']), $row['step']], $late->json('data')));
        $this->open('hrHead', 'staff2')->assertJsonPath('data.can.pass', true)->assertJsonPath('data.can.pass_needs_reason', true)->assertJsonPath('data.can.return', false);
    }

    public function test_the_routes_filters_hold_what_each_list_holds(): void
    {
        $filters = function (string $as, string $view): array {
            Sanctum::actingAs($this->user($as));
            $data = $this->getJson("/api/performance/evaluations/filters?view={$view}")->assertOk()->json('data');

            return [array_column($data['cycles'], 'id'), array_column($data['divisions'], 'id')];
        };
        $theirs = [[$this->cycle->id], [$this->units['a']->id]];

        $this->complete('staff');
        $this->assertSame($theirs, $filters('headA', 'awaiting_me'));
        $this->assertSame($theirs, $filters('headA', 'unit'));
        $this->assertSame([[], []], $filters('headA1', 'awaiting_me'));
        $this->assertSame([[], []], $filters('headA1', 'unit'));

        $this->publish('staff');
        $this->assertSame([[], []], $filters('headA', 'awaiting_me'));
        $this->assertSame($theirs, $filters('headA1', 'unit'));
        $this->assertSame([[], []], $filters('staff', 'unit'));
    }

    public function test_the_unit_list_filters_and_counts_agree(): void
    {
        $this->complete('staff');
        $this->assertEqualsCanonicalizing(['headA', 'headA1', 'staff', 'staff2'], $this->names($this->list('viewA', 'view=unit')));
        $this->assertSame(['headB'], $this->names($this->list('viewB', 'view=unit')));
        $this->assertCount(9, $this->names($this->list('gm', 'view=unit&per_page=50')));
        $this->assertCount(8, $this->names($this->list('hrHead', 'view=unit&per_page=50')));
        $this->assertSame([], $this->names($this->list('headA1', 'view=unit')));
        $this->assertSame([], $this->names($this->list('clerk1', 'view=unit')));

        $row = $this->list('viewA', 'view=unit&status='.EvaluationStatus::Review->value);
        $this->assertSame(['staff'], $this->names($row));
        $this->assertSame(['مراجعة المدير الأعلى', '80.0', 2], [$row->json('data.0.status_label'), $row->json('data.0.result'), $row->json('data.0.band')]);

        $page = $this->list('gm', "view=unit&division_id={$this->units['a']->id}&per_page=3");
        $this->assertSame([3, 4], [count($page->json('data')), $page->json('meta.total')]);
        $this->list('gm', 'view=unit&status=9')->assertUnprocessable();
    }

    public function test_lists_cost_a_fixed_number_of_queries(): void
    {
        foreach (['staff', 'staff2'] as $person) {
            $this->complete($person);
        }
        $cost = function (string $as, string $query): int {
            $this->list($as, $query)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->list($as, $query)->assertOk();

            return count(DB::getQueryLog());
        };

        $this->assertSame($cost('headA', 'view=awaiting_me&per_page=1'), $cost('headA', 'view=awaiting_me'));
        $this->assertSame($cost('gm', 'view=unit&per_page=1'), $cost('gm', 'view=unit&per_page=50'));
    }
}
