<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PlanStatus;
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Tasks\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

/** One quarter for the whole company, and the next one started: through the API only, each person at their own lists. */
class FullQuarterTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    private const REASON = 'سبب سرّي للدرجة';

    /** @var array<string, array<int, mixed>> what each employee's own routes answered, by person and when */
    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->scorer('clerk1');
        $this->scorer('clerk2');
        $this->grant($this->accountOf($this->people['headPerf']), 'performance.cycles.manage');
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $data */
    private function ask(string $person, string $method, string $path, array $data = []): TestResponse
    {
        Sanctum::actingAs($this->accountOf($this->people[$person]));

        return $this->json($method, "/api/{$path}", $data);
    }

    /** @param  array<string, mixed>  $data */
    private function done(string $person, string $method, string $path, array $data = []): mixed
    {
        return $this->ask($person, $method, $path, $data)->assertSuccessful()->json('data');
    }

    private function id(string $person, int $cycle): int
    {
        return $this->evaluationOf($person, PerformanceCycle::findOrFail($cycle))->id;
    }

    /**
     * Submit all that a person's own list holds, each criterion with a score
     * and a reason.
     *
     * @param  array<int, int>  $scores  evaluation id → its score, 4 for the rest
     * @param  array<int, int>  $skip  evaluation ids left
     */
    private function enter(string $person, array $scores = [], array $skip = []): void
    {
        foreach (['to_enter' => 'manager', 'hr_entry' => 'hr'] as $view => $part) {
            foreach ($this->done($person, 'GET', "performance/evaluations?view={$view}&per_page=50") as $row) {
                if (in_array($row['id'], $skip, true)) {
                    continue;
                }
                $path = "performance/evaluations/{$row['id']}/parts/{$part}";
                $form = $this->done($person, 'GET', $path);
                $draft = [];
                foreach ($form['criteria'] as $criterion) {
                    if ($criterion['applicable']) {
                        $draft[$criterion['criterion']] = ['score' => $scores[$row['id']] ?? 4, 'reason' => self::REASON];
                    }
                }
                $this->done($person, 'PUT', $path, ['scores' => $draft]);
                $this->done($person, 'POST', "{$path}/submit");
            }
        }
    }

    /** Everyone's lists, until nobody but المدير العام has anything left. */
    private function passAll(): void
    {
        do {
            $passed = 0;
            foreach (array_keys($this->people) as $person) {
                foreach ($this->done($person, 'GET', 'performance/evaluations?view=awaiting_me&per_page=50') as $row) {
                    $this->done($person, 'POST', "performance/evaluations/{$row['id']}/pass");
                    $passed++;
                }
            }
        } while ($passed > 0);
    }

    /** @return int how many batches were ready and approved */
    private function approveReady(): int
    {
        $ready = array_filter($this->done('gm', 'GET', 'performance/batches'), static fn (array $batch): bool => $batch['ready']);
        foreach ($ready as $batch) {
            $path = "performance/cycles/{$batch['cycle']['id']}/batches/{$batch['division']['id']}";
            $this->done('gm', 'POST', "{$path}/approve", ['stamp' => $this->done('gm', 'GET', $path)['stamp']]);
        }

        return count($ready);
    }

    /** Each employee opens what is theirs. */
    private function everyoneLooks(string $when): void
    {
        foreach (array_keys($this->people) as $person) {
            $this->told["{$person} {$when}"] = array_map(fn (string $path): mixed => $this->done($person, 'GET', $path), ['me/evaluations', 'me/summary', 'auth/notifications']);
        }
    }

    public function test_a_quarter_end_to_end(): void
    {
        $this->tasksOnTime($this->people['staff'], 16);
        $this->dueTask($this->people['staff2'], '2027-03-20');

        // 04-03: HR opens the quarter and starts entry.
        $cycle = $this->done('headPerf', 'POST', 'performance/cycles', ['year' => 2027, 'quarter' => 1])['id'];
        $this->done('headPerf', 'POST', "performance/cycles/{$cycle}/start");
        $id = fn (string $person): int => $this->id($person, $cycle);

        // 04-05: all enter but headA1, who leaves staff2 past the deadline. Clerk2 does badly.
        $this->today('2027-04-05');
        $this->enter('clerk1', [$id('clerk2') => 1]);
        $this->enter('clerk2');
        $this->enter('headA1', skip: [$id('staff2')]);
        $this->enter('headPerf', [$id('clerk2') => 2]);
        foreach (['headA', 'hrHead', 'gm', 'headB'] as $person) {
            $this->enter($person);
        }
        $this->everyoneLooks('after entry');

        // 04-06: sent back from the review, then from the verification.
        $this->today('2027-04-06');
        $back = ['reason' => 'راجع هذا الجزء'];
        $this->done('headA', 'POST', "performance/evaluations/{$id('staff')}/return", ['parts' => ['manager']] + $back);
        $this->enter('headA1', skip: [$id('staff2')]);
        $this->done('headA', 'POST', "performance/evaluations/{$id('staff')}/pass");
        $this->done('hrHead', 'POST', "performance/evaluations/{$id('staff')}/return", ['parts' => ['hr']] + $back);
        $this->enter('clerk1');
        // Corrected, it takes every step again: the review first.
        $this->ask('hrHead', 'POST', "performance/evaluations/{$id('staff')}/pass")->assertForbidden();

        // 04-14: the late one passes up, and headA takes it over.
        $this->today('2027-04-14');
        $this->artisan('performance:daily')->assertSuccessful();
        $this->assertSame([$id('staff2')], array_column($this->done('headA', 'GET', 'performance/evaluations?view=to_enter'), 'id'));
        $this->enter('headA');
        $this->passAll();

        // Sent back from المدير العام's: the batch goes without it, and it comes after, alone.
        $this->done('gm', 'POST', "performance/evaluations/{$id('headA')}/return", ['parts' => ['hr']] + $back);
        $this->assertSame(3, $this->approveReady());
        $this->assertSame(EvaluationStatus::Entry, PerformanceEvaluation::findOrFail($id('headA'))->status);
        $this->assertSame(CycleStatus::Entry, PerformanceCycle::findOrFail($cycle)->status);
        $this->everyoneLooks('after approval');
        $this->enter('clerk1');
        $this->passAll();
        $this->assertSame(1, $this->approveReady());
        $this->assertSame(CycleStatus::Completed, PerformanceCycle::findOrFail($cycle)->status);

        // 04-18: one is acknowledged; one asks for a review, and one score rises.
        $this->today('2027-04-18');
        $this->done('staff', 'POST', "me/evaluations/{$id('staff')}/acknowledge");
        $this->done('staff2', 'POST', "me/evaluations/{$id('staff2')}/review-request", ['reason' => 'أنجزت ما لم يُحسب لي']);
        $this->everyoneLooks('while reviewing');
        // headA entered it in headA1's place, so the manager above headA decides.
        $this->ask('headA', 'POST', "performance/evaluations/{$id('staff2')}/review-request/decide", ['change' => false, 'reason' => 'الدرجات صحيحة'])->assertForbidden();
        $this->done('gm', 'POST', "performance/evaluations/{$id('staff2')}/review-request/decide", [
            'change' => true, 'reason' => 'الدليل مقنع', 'scores' => ['manager' => ['4' => ['score' => 5, 'reason' => self::REASON]]],
        ]);
        $this->done('hrHead', 'POST', "performance/evaluations/{$id('staff2')}/review-request/confirm");

        // 04-20: one is reopened, scored again and approved again.
        $this->today('2027-04-20');
        $this->done('hrHead', 'POST', "performance/evaluations/{$id('headB')}/reopen", ['reason' => 'صُحّحت إجازاته']);
        $this->everyoneLooks('while reopened');
        $this->enter('gm', [$id('headB') => 5]);
        $this->enter('clerk1', [$id('headB') => 5]);
        $this->passAll();
        $this->assertSame(1, $this->approveReady());

        // The low result opened a plan, and their manager gives it a task.
        $plan = $this->done('headPerf', 'GET', 'performance/plans?state=empty');
        $this->assertSame([$this->people['clerk2']->id], array_column(array_column($plan, 'employee'), 'id'));
        $this->done('headPerf', 'POST', "performance/plans/{$plan[0]['id']}/tasks", ['title' => 'أرشفة العقود', 'due_date' => '2027-05-20']);

        // Every one is over, with its versions; each employee has their own row.
        $versions = $results = [];
        foreach (array_keys($this->people) as $person) {
            if ($person === 'gm') {
                $this->assertSame([], $this->done('gm', 'GET', 'me/evaluations'));

                continue;
            }
            $evaluation = PerformanceEvaluation::findOrFail($id($person));
            $this->assertSame(EvaluationStatus::Published, $evaluation->status, $person);
            $versions[$person] = $evaluation->versions()->reorder('number')->get()->map(static fn ($version): VersionOrigin => $version->origin)->all();
            $rows = $this->done($person, 'GET', 'me/evaluations');
            $this->assertSame([$id($person)], array_column($rows, 'id'), $person);
            $results[$person] = $rows[0]['result'];
        }
        $once = [VersionOrigin::Approval];
        $this->assertSame([
            'headA'  => $once, 'headA1' => $once, 'staff' => $once, 'staff2' => [...$once, VersionOrigin::Review], 'headB' => [...$once, VersionOrigin::Reopening],
            'hrHead' => $once, 'headPerf' => $once, 'clerk1' => $once, 'clerk2' => $once,
        ], $versions);
        $this->assertSame(['80.0', '100.0'], [$results['staff'], $results['headB']]);
        $this->assertGreaterThan(80.0, (float) $results['staff2']);
        $this->assertLessThan(50.0, (float) $results['clerk2']);
        $this->assertSame(0, Task::query()->whereDate('due_date', '<=', '2027-03-31')->whereNull('locked_at')->count());

        // 07-03: the second quarter starts; its tasks are its own, and the plan has ended.
        $this->everyoneLooks('at the end');
        $this->today('2027-07-03');
        $this->artisan('performance:daily')->assertSuccessful();
        $this->assertSame(PlanStatus::Ended, ImprovementPlan::query()->sole()->status);
        $next = $this->done('headPerf', 'POST', 'performance/cycles', ['year' => 2027, 'quarter' => 2])['id'];
        $this->done('headPerf', 'POST', "performance/cycles/{$next}/start");
        $this->assertSame(9, PerformanceEvaluation::query()->where('cycle_id', $next)->where('status', EvaluationStatus::Entry)->count());
        $this->assertSame(CycleStatus::Completed, PerformanceCycle::findOrFail($cycle)->status);

        $open = Task::query()->where('assignee_id', $this->people['clerk2']->id)->sole();
        $this->assertNull($open->locked_at);
        foreach (array_keys($this->people) as $person) {
            $this->enter($person);
        }
        $this->passAll();
        $this->assertSame(3, $this->approveReady());
        $this->assertNotNull($open->refresh()->locked_at);
        $this->everyoneLooks('next quarter');
        $this->assertCount(2, $this->done('clerk2', 'GET', 'me/evaluations'));

        // No employee was ever told a score, a reason, or who gave them.
        foreach ($this->told as $who => $body) {
            $plain = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(self::REASON, $plain, $who);
            $this->assertStringNotContainsString('"score"', $plain, $who);
            $this->assertStringNotContainsString('"evaluator"', $plain, $who);
        }
    }
}
