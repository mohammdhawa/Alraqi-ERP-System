<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceEvent;
use App\Modules\Performance\Models\PerformanceScore;
use App\Modules\Tasks\Enums\TaskStatus;
use App\Modules\Tasks\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

class PartSubmitTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    /** Criteria 4, 5, 7 and 8 and the manager's 2, as a plain form would hold them. */
    private const PLAIN = [2 => ['score' => 3], 4 => ['score' => 4], 5 => ['score' => 3], 7 => ['score' => 4], 8 => ['not_available' => true, 'reason' => 'عمل مكتبي']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->scorer('clerk1');
        $this->started();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function url(string $of, string $part): string
    {
        return "/api/performance/evaluations/{$this->evaluationOf($of)->id}/parts/{$part}";
    }

    /** @param  array<int, array<string, mixed>>  $scores */
    private function draft(string $as, string $of, string $part, array $scores): void
    {
        Sanctum::actingAs($this->accountOf($this->people[$as]));
        $this->putJson($this->url($of, $part), ['scores' => $scores])->assertOk();
    }

    private function submit(string $as, string $of, string $part): TestResponse
    {
        Sanctum::actingAs($this->accountOf($this->people[$as]));

        return $this->postJson($this->url($of, $part).'/submit');
    }

    private function score(string $of, int $criterion, EvaluationPart $part = EvaluationPart::Manager): PerformanceScore
    {
        return $this->evaluationOf($of)->scores()->where(['criterion' => $criterion, 'part' => $part])->sole();
    }

    /** Fifteen tasks on time and one left open: 93.75%, proposed 4. Cancelling the open one makes it 5. */
    private function tasksProposingFour(string $of): Task
    {
        $this->tasksOnTime($this->people[$of], 15);

        return $this->dueTask($this->people[$of], '2027-03-01');
    }

    public function test_a_complete_part_is_submitted(): void
    {
        $this->tasksProposingFour('staff');
        $this->draft('headA1', 'staff', 'manager', self::PLAIN + [3 => ['score' => 4]]);

        $this->submit('headA1', 'staff', 'manager')->assertOk()
            ->assertJsonPath('message', 'تم رفع التقييم.')
            ->assertJsonPath('data.submitted', true)
            ->assertJsonPath('data.can_enter', false)
            ->assertJsonPath('data.submitted_by.id', $this->people['headA1']->id);

        $staff = $this->evaluationOf('staff');
        $this->assertSame($this->people['headA1']->id, $staff->manager_submitted_by);
        $this->assertNotNull($staff->manager_submitted_at);
        $this->assertNull($staff->hr_submitted_at);
        $tasks = $this->score('staff', 3);
        $this->assertSame([4, 4, false, 16, 93.75], [$tasks->proposed, $tasks->score, $tasks->not_available, $tasks->figures['counted'], $tasks->figures['ratio']]);
        $this->assertNull($this->score('staff', 4)->proposed);

        $event = PerformanceEvent::query()->sole();
        $this->assertSame([PerformanceEventType::PartSubmitted, $staff->id, $this->accountOf($this->people['headA1'])->id], [$event->type, $event->evaluation_id, $event->actor_id]);
        $this->assertSame('manager', $event->data['part']);
        $this->assertSame([2, 3, 4, 5, 7, 8], array_column($event->data['scores'], 'criterion'));
        $this->assertSame([null, true, 'عمل مكتبي'], [$event->data['scores'][5]['score'], $event->data['scores'][5]['not_available'], $event->data['scores'][5]['reason']]);
    }

    public function test_every_fault_is_named_at_once(): void
    {
        $this->tasksProposingFour('staff');
        $this->draft('headA1', 'staff', 'manager', [2 => ['score' => 3], 3 => ['score' => 4], 5 => ['score' => 5], 7 => ['score' => 4], 8 => ['score' => 3]]);

        $this->submit('headA1', 'staff', 'manager')->assertUnprocessable()->assertJsonPath('errors', [
            'scores.4' => ['أدخل درجة هذا المعيار أو اختر «غير متاح».'],
            'scores.5' => ['السبب مطلوب لهذه الدرجة.'],
        ]);

        $this->assertNull($this->evaluationOf('staff')->manager_submitted_at);
        $this->assertNull($this->score('staff', 3)->figures);
        $this->assertSame(0, PerformanceEvent::query()->count());
    }

    public function test_a_proposal_that_moved_must_be_seen_again(): void
    {
        $open = $this->tasksProposingFour('staff');
        $this->draft('headA1', 'staff', 'manager', self::PLAIN + [3 => ['score' => 4]]);
        $open->update(['status' => TaskStatus::Cancelled]);

        $this->submit('headA1', 'staff', 'manager')->assertUnprocessable()
            ->assertJsonPath('errors', ['scores.3' => ['الدرجة تخالف المقترح (5)، فالسبب مطلوب.']]);

        $this->draft('headA1', 'staff', 'manager', [3 => ['score' => 5]]);
        $this->submit('headA1', 'staff', 'manager')->assertOk();
        $this->assertSame([5, 5], [$this->score('staff', 3)->proposed, $this->score('staff', 3)->score]);
    }

    public function test_a_reason_for_an_older_proposal_does_not_pass(): void
    {
        $open = $this->tasksProposingFour('staff');
        $this->draft('headA1', 'staff', 'manager', self::PLAIN + [3 => ['score' => 3, 'reason' => 'أقل من المقترح 4']]);
        $open->update(['status' => TaskStatus::Cancelled]);

        $this->submit('headA1', 'staff', 'manager')->assertUnprocessable()
            ->assertJsonPath('errors', ['scores.3' => ['صار المقترح (5) بعد حفظ المسودة. راجع الدرجة ثم احفظها من جديد.']]);

        // Another criterion saved alone is not a look at this one.
        $this->draft('headA1', 'staff', 'manager', [5 => ['score' => 4]]);
        $this->submit('headA1', 'staff', 'manager')->assertUnprocessable();

        $this->draft('headA1', 'staff', 'manager', [3 => ['score' => 3, 'reason' => 'أُعيد عمل كثير']]);
        $this->submit('headA1', 'staff', 'manager')->assertOk();
        $this->assertSame([5, 3, 'أُعيد عمل كثير'], [$this->score('staff', 3)->proposed, $this->score('staff', 3)->score, $this->score('staff', 3)->reason]);
    }

    public function test_a_proposal_may_be_changed_with_a_reason(): void
    {
        $this->tasksOnTime($this->people['staff'], 4);
        $this->draft('headA1', 'staff', 'manager', self::PLAIN + [3 => ['score' => 4, 'reason' => 'أُعيد عمل كثير']]);

        $this->submit('headA1', 'staff', 'manager')->assertOk();
        $this->assertSame([5, 4, 'أُعيد عمل كثير'], [$this->score('staff', 3)->proposed, $this->score('staff', 3)->score, $this->score('staff', 3)->reason]);
    }

    public function test_under_three_tasks_is_not_available_by_itself(): void
    {
        $this->tasksOnTime($this->people['staff'], 2);
        $this->draft('headA1', 'staff', 'manager', self::PLAIN + [3 => ['score' => 4, 'reason' => 'اجتهد']]);

        $response = $this->submit('headA1', 'staff', 'manager')->assertOk();
        $tasks = $this->score('staff', 3);
        $this->assertSame([true, null, null, null, 2], [$tasks->not_available, $tasks->score, $tasks->proposed, $tasks->reason, $tasks->figures['counted']]);
        $this->assertFalse(collect($response->json('data.criteria'))->firstWhere('criterion', 3)['applicable']);

        // Nobody has to have opened it: with no draft of 03 at all, the same.
        $this->draft('headA1', 'staff2', 'manager', self::PLAIN);
        $this->submit('headA1', 'staff2', 'manager')->assertOk();
        $this->assertTrue($this->score('staff2', 3)->not_available);
    }

    public function test_both_parts_in_store_the_result(): void
    {
        $this->tasksProposingFour('staff');
        $this->attend($this->people['staff']);
        $this->draft('headA1', 'staff', 'manager', self::PLAIN + [3 => ['score' => 4]]);
        $this->submit('headA1', 'staff', 'manager')->assertOk();
        $this->assertSame([null, null, null], [$this->evaluationOf('staff')->weights_scored, $this->evaluationOf('staff')->result, $this->evaluationOf('staff')->band]);

        $this->draft('clerk1', 'staff', 'hr', [1 => ['score' => 5], 2 => ['score' => 4], 6 => ['score' => 5, 'reason' => 'ملفه كامل']]);
        $response = $this->submit('clerk1', 'staff', 'hr')->assertOk();

        $staff = $this->evaluationOf('staff');
        $this->assertSame([90, '81.1', Band::VeryGood, EvaluationStatus::Review], [$staff->weights_scored, $staff->result, $staff->band, $staff->status]);
        $this->assertSame([], $this->score('staff', 1, EvaluationPart::Hr)->figures['days']);
        // Nobody is shown it yet (plan G1).
        $this->assertStringNotContainsString('81.1', json_encode($response->json()));
        $this->assertArrayNotHasKey('result', $response->json('data'));
    }

    public function test_under_the_minimum_stores_no_result(): void
    {
        $hr = [1 => ['score' => 3, 'reason' => 'حضوره خارج النظام'], 2 => ['score' => 3], 6 => ['score' => 3]];
        $manager = self::PLAIN;

        // 03 and 08 out: exactly 60.
        $this->draft('headA1', 'staff', 'manager', $manager);
        $this->submit('headA1', 'staff', 'manager')->assertOk();
        $this->draft('clerk1', 'staff', 'hr', $hr);
        $this->submit('clerk1', 'staff', 'hr')->assertOk();
        $this->assertSame(60, $this->evaluationOf('staff')->weights_scored);
        $this->assertNotNull($this->evaluationOf('staff')->result);

        // 07 out as well: 55.
        $this->draft('headA1', 'staff2', 'manager', [7 => ['not_available' => true, 'reason' => 'يعمل وحده']] + $manager);
        $this->submit('headA1', 'staff2', 'manager')->assertOk();
        $this->draft('clerk1', 'staff2', 'hr', $hr);
        $this->submit('clerk1', 'staff2', 'hr')->assertOk();
        $staff2 = $this->evaluationOf('staff2');
        $this->assertSame([55, null, null, EvaluationStatus::Review], [$staff2->weights_scored, $staff2->result, $staff2->band, $staff2->status]);
    }

    public function test_the_general_manager_submits_hr_managers_whole_part(): void
    {
        $this->draft('gm', 'hrHead', 'manager', self::PLAIN + [1 => ['score' => 4, 'reason' => 'يداوم خارج النظام'], 6 => ['score' => 4]]);
        $this->submit('gm', 'hrHead', 'manager')->assertOk();

        $hrHead = $this->evaluationOf('hrHead');
        $this->assertSame([60, $this->people['gm']->id, null], [$hrHead->weights_scored, $hrHead->manager_submitted_by, $hrHead->hr_submitted_at]);
        // 15×4 + 10×3 + 15×4 + 10×3 + 5×4 + 5×4 = 220 of 300.
        $this->assertSame('73.3', $hrHead->result);
        $this->assertSame(1, $hrHead->scores()->where('criterion', 2)->count());
    }

    public function test_a_part_is_submitted_once(): void
    {
        $this->draft('headA1', 'staff', 'manager', self::PLAIN);
        $this->today('2027-04-14');
        $this->submit('headA', 'staff', 'manager')->assertOk();

        foreach (['headA1', 'headA'] as $again) {
            $this->submit($again, 'staff', 'manager')->assertUnprocessable()->assertJsonPath('message', 'رُفع هذا الجزء، فلا يُعدَّل.');
        }
        $this->assertSame(1, PerformanceEvent::query()->count());
        $this->assertSame($this->people['headA']->id, $this->evaluationOf('staff')->manager_submitted_by);
    }

    public function test_only_those_who_may_enter_submit(): void
    {
        foreach ([['headA', 'staff', 'manager'], ['staff', 'staff', 'manager'], ['headA1', 'staff', 'hr'], ['clerk1', 'clerk1', 'hr'], ['clerk1', 'hrHead', 'hr']] as [$as, $of, $part]) {
            $this->submit($as, $of, $part)->assertForbidden()->assertJsonPath('message', 'لا يمكنك فتح هذا التقييم.');
        }
    }

    public function test_hr_submits_a_page_at_once(): void
    {
        $complete = [1 => ['score' => 1], 2 => ['score' => 3], 6 => ['score' => 3]];
        $this->draft('clerk1', 'staff', 'hr', $complete);
        $this->draft('clerk1', 'staff2', 'hr', $complete);
        $this->draft('clerk1', 'headA', 'hr', [1 => ['score' => 1], 2 => ['score' => 3]]);
        $ids = array_map(fn (string $person): int => $this->evaluationOf($person)->id, ['staff', 'headA', 'clerk1', 'staff2']);

        $this->postJson('/api/performance/evaluations/submit-hr', ['evaluation_ids' => [...$ids, 999999]])->assertOk()
            ->assertJsonPath('message', 'رُفع 2 من 5.')
            ->assertJsonPath('data.submitted', [$ids[0], $ids[3]])
            ->assertJsonPath('data.refused', [
                ['id' => $ids[1], 'errors' => ['scores.6' => ['أدخل درجة هذا المعيار أو اختر «غير متاح».']]],
                ['id' => $ids[2], 'errors' => ['evaluation' => ['لا يمكنك فتح هذا التقييم.']]],
                ['id' => 999999, 'errors' => ['evaluation' => ['لا يمكنك فتح هذا التقييم.']]],
            ]);

        $this->assertSame([$ids[0], $ids[3]], PerformanceEvaluation::query()->whereNotNull('hr_submitted_at')->orderBy('id')->pluck('id')->sortBy(fn ($id) => array_search($id, $ids, true))->values()->all());

        $this->postJson('/api/performance/evaluations/submit-hr', ['evaluation_ids' => []])->assertUnprocessable();
        $this->postJson('/api/performance/evaluations/submit-hr', ['evaluation_ids' => range(1, 51)])->assertUnprocessable();
        $this->postJson('/api/performance/evaluations/submit-hr', ['evaluation_ids' => [1, 1]])->assertUnprocessable();
    }

    public function test_a_stored_score_does_not_move(): void
    {
        $open = $this->tasksProposingFour('staff');
        $this->attend($this->people['staff'], ['2027-01-04']);
        $this->draft('headA1', 'staff', 'manager', self::PLAIN + [3 => ['score' => 4]]);
        $manager = $this->submit('headA1', 'staff', 'manager')->assertOk()->json('data.criteria');
        $this->draft('clerk1', 'staff', 'hr', [1 => ['score' => 4], 2 => ['score' => 4], 6 => ['score' => 3]]);
        $hr = $this->submit('clerk1', 'staff', 'hr')->assertOk()->json('data.criteria');

        $open->update(['status' => TaskStatus::Cancelled]);
        AttendanceRecord::query()->where('employee_id', $this->people['staff']->id)->delete();

        $figures = static fn (array $criteria): array => array_map(static fn (array $row): array => [$row['criterion'], $row['proposed'], $row['score'], $row['figures']], $criteria);
        Sanctum::actingAs($this->accountOf($this->people['headA1']));
        $this->assertSame($figures($manager), $figures($this->getJson($this->url('staff', 'manager'))->json('data.criteria')));
        Sanctum::actingAs($this->accountOf($this->people['clerk1']));
        $this->assertSame($figures($hr), $figures($this->getJson($this->url('staff', 'hr'))->json('data.criteria')));
    }
}
