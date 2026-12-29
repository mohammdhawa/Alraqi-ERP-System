<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Auth\Models\Notification;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\CycleDeadlines;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

/** 2027-04-03 is a Saturday: entry starts then and is due on Tuesday 04-13. */
class EntryNotificationTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    private const WAITING = 'عدد التقييمات بانتظار إدخالك: %d. المهلة: %s.';

    private const PASSED_UP = 'عدد التقييمات التي تأخر مديرها المباشر: %d.';

    private const HR_LATE = 'عدد التقييمات التي تنتظر جزء الموارد البشرية: %d.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->scorer('clerk1');
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** The morning's run of a day, and what it sent of one type. @return array<string, array<int, string>> person → bodies */
    private function morning(string $date, string $type): array
    {
        Notification::query()->delete();
        Carbon::setTestNow(Carbon::parse("{$date} 08:00:00", config('attendance.timezone')));
        $this->artisan('performance:daily')->assertSuccessful();

        return $this->sent($type);
    }

    /** @return array<string, array<int, string>> */
    private function sent(string $type): array
    {
        $sent = [];
        foreach ($this->people as $name => $person) {
            $bodies = Notification::query()->where('user_id', $this->accountOf($person)->id)->where('type', $type)->pluck('body')->all();
            if ($bodies !== []) {
                $sent[$name] = $bodies;
            }
        }
        ksort($sent);

        return $sent;
    }

    private function submitted(string $part, string ...$people): void
    {
        foreach ($people as $person) {
            $this->evaluationOf($person)->update(["{$part}_submitted_at" => now()]);
        }
    }

    public function test_the_start_tells_each_once_with_a_count(): void
    {
        $cycle = $this->cycle();
        $this->actingAsUserWithPermissions(['performance.cycles.manage']);
        $this->postJson("/api/performance/cycles/{$cycle->id}/start")->assertOk();

        $body = static fn (int $count): array => [sprintf(self::WAITING, $count, '2027-04-13')];
        $expected = ['clerk1' => $body(7), 'gm' => $body(3), 'headA' => $body(1), 'headA1' => $body(2), 'headPerf' => $body(2), 'hrHead' => $body(1)];
        $this->assertSame($expected, $this->sent('performance.entry_started'));

        $one = Notification::query()->where('type', 'performance.entry_started')->firstOrFail();
        $this->assertSame(['بدأ إدخال التقييم', 'performance_cycle', $cycle->id], [$one->title, $one->reference_type, (int) $one->reference_id]);

        $this->postJson("/api/performance/cycles/{$cycle->id}/start")->assertUnprocessable();
        $this->assertSame($expected, $this->sent('performance.entry_started'));
    }

    public function test_an_evaluator_who_also_scores_gets_one_message(): void
    {
        $this->scorer('headA');
        $cycle = $this->cycle();
        $this->actingAsUserWithPermissions(['performance.cycles.manage']);
        $this->postJson("/api/performance/cycles/{$cycle->id}/start")->assertOk();

        // Their one evaluation, and HR's part of everyone outside their own division but HR's manager.
        $this->assertSame([sprintf(self::WAITING, 5, '2027-04-13')], $this->sent('performance.entry_started')['headA']);
    }

    public function test_two_days_before(): void
    {
        $this->started();
        $this->submitted('manager', 'staff', 'staff2');
        $this->submitted('hr', 'staff');

        $this->assertSame([], $this->morning('2027-04-10', 'performance.entry_due_soon'));
        $body = static fn (int $count): array => [sprintf(self::WAITING, $count, '2027-04-13')];
        $this->assertSame(
            ['clerk1' => $body(6), 'gm' => $body(3), 'headA' => $body(1), 'headPerf' => $body(2), 'hrHead' => $body(1)],
            $this->morning('2027-04-11', 'performance.entry_due_soon'),
        );
        $this->assertSame([], $this->morning('2027-04-12', 'performance.entry_due_soon'));
        $this->assertSame([], $this->morning('2027-04-14', 'performance.entry_due_soon'));
    }

    public function test_each_division_is_reminded_by_its_own_deadline(): void
    {
        $cycle = $this->started();
        $this->extend($cycle, 'a', '2027-04-20');

        $this->assertSame([sprintf(self::WAITING, 2, '2027-04-13')], $this->morning('2027-04-11', 'performance.entry_due_soon')['gm']);
        // Two days before is a Sunday.
        $late = $this->morning('2027-04-18', 'performance.entry_due_soon');
        $this->assertSame([sprintf(self::WAITING, 1, '2027-04-20')], $late['gm']);
        $this->assertSame([sprintf(self::WAITING, 4, '2027-04-20')], $late['clerk1']);
        $this->assertArrayNotHasKey('headPerf', $late);
    }

    public function test_a_late_part_is_passed_up_once(): void
    {
        $this->started();

        $this->assertSame([], $this->morning('2027-04-13', 'performance.entry_passed_up'));
        $two = [sprintf(self::PASSED_UP, 2)];
        $this->assertSame(['gm' => $two, 'headA' => $two, 'hrHead' => $two], $this->morning('2027-04-14', 'performance.entry_passed_up'));
        $this->assertSame([], $this->morning('2027-04-15', 'performance.entry_passed_up'));
    }

    public function test_a_submitted_part_is_not_passed_up(): void
    {
        $this->started();
        $this->submitted('manager', 'staff', 'staff2', 'headA1', 'headPerf', 'clerk1');

        $this->assertSame(['hrHead' => [sprintf(self::PASSED_UP, 1)]], $this->morning('2027-04-14', 'performance.entry_passed_up'));
    }

    public function test_a_day_off_moves_it_to_the_next_working_day(): void
    {
        $cycle = $this->started();
        $this->extend($cycle, 'a', '2027-04-15');

        $this->assertSame([], $this->morning('2027-04-16', 'performance.entry_passed_up'));
        $this->assertSame(['gm' => [sprintf(self::PASSED_UP, 1)], 'headA' => [sprintf(self::PASSED_UP, 2)]], $this->morning('2027-04-17', 'performance.entry_passed_up'));
    }

    public function test_a_vacated_post_passes_to_its_new_holder(): void
    {
        $this->started();
        $this->today('2027-04-05');
        $this->units['a1']->update(['manager_id' => $this->people['staff2']->id]);

        $sent = $this->morning('2027-04-14', 'performance.entry_passed_up');
        $this->assertSame([sprintf(self::PASSED_UP, 1)], $sent['staff2']);
        $this->assertSame([sprintf(self::PASSED_UP, 1)], $sent['headA']);
        Sanctum::actingAs($this->accountOf($this->people['staff2']));
        $this->assertSame([$this->people['staff']->id], array_column(array_column($this->getJson('/api/performance/evaluations?view=to_enter')->json('data'), 'employee'), 'id'));
    }

    public function test_an_inactive_unit_is_no_step(): void
    {
        $this->started();
        $sent = function (): array {
            $sent = $this->morning('2027-04-14', 'performance.entry_passed_up');
            foreach ($sent as $name => $bodies) {
                Sanctum::actingAs($this->accountOf($this->people[$name]));
                $list = $this->getJson('/api/performance/evaluations?view=to_enter')->json('data');
                $this->assertLessThanOrEqual(count(array_filter(array_column($list, 'passed_up'))), (int) filter_var($bodies[0], FILTER_SANITIZE_NUMBER_INT));
            }

            return $sent;
        };

        // The section's head is the one who is late: their manager hears, not they.
        $this->units['a1']->update(['is_active' => false]);
        $two = [sprintf(self::PASSED_UP, 2)];
        $this->assertSame(['gm' => $two, 'headA' => $two, 'hrHead' => $two], $sent());

        // The division's head can open nothing: the next one up hears of all.
        $this->units['a1']->update(['is_active' => true]);
        $this->units['a']->update(['is_active' => false]);
        $this->assertSame(['gm' => [sprintf(self::PASSED_UP, 4)], 'hrHead' => $two], $sent());
    }

    public function test_someone_with_no_active_account_is_passed_over(): void
    {
        $this->started();
        $this->accountOf($this->people['headA'])->update(['is_active' => false]);

        $this->assertSame([sprintf(self::PASSED_UP, 4)], $this->morning('2027-04-14', 'performance.entry_passed_up')['gm']);
    }

    public function test_a_returned_part_is_reminded_by_its_own_days(): void
    {
        $this->started();
        PerformanceEvaluation::query()->update(['manager_submitted_at' => now(), 'hr_submitted_at' => now()]);
        $staff = PerformanceEvaluation::query()->where('employee_id', $this->people['staff']->id)->sole();
        // Returned with days of its own, in a cycle that is over otherwise.
        $staff->update(['manager_submitted_at' => null, 'entry_due_on' => '2027-04-28']);
        PerformanceEvaluation::query()->whereKeyNot($staff->id)->update(['status' => 5]);
        PerformanceCycle::query()->update(['status' => 3]);

        $this->assertSame([], $this->morning('2027-04-14', 'performance.entry_passed_up'));
        $this->assertSame(['headA1' => [sprintf(self::WAITING, 1, '2027-04-28')]], $this->morning('2027-04-26', 'performance.entry_due_soon'));
        $this->assertSame(['headA' => [sprintf(self::PASSED_UP, 1)]], $this->morning('2027-04-29', 'performance.entry_passed_up'));
    }

    public function test_whoever_entered_hrs_part_is_passed_over(): void
    {
        $this->started();
        $this->evaluationOf('staff')->update(['hr_submitted_by' => $this->people['headA']->id, 'hr_submitted_at' => now()]);

        $sent = $this->morning('2027-04-14', 'performance.entry_passed_up');
        $this->assertSame([[sprintf(self::PASSED_UP, 1)], [sprintf(self::PASSED_UP, 3)]], [$sent['headA'], $sent['gm']]);
    }

    public function test_the_general_managers_late_parts_go_nowhere(): void
    {
        $this->started();
        $others = PerformanceEvaluation::query()->where('evaluator_id', '!=', $this->people['gm']->id)->pluck('id');
        PerformanceEvaluation::query()->whereKey($others)->update(['manager_submitted_at' => now()]);

        $this->assertSame([], $this->morning('2027-04-14', 'performance.entry_passed_up'));
    }

    public function test_hrs_manager_hears_daily_while_hr_is_late(): void
    {
        $this->started();

        $this->assertSame([], $this->morning('2027-04-13', 'performance.hr_entry_late'));
        foreach (['2027-04-14' => true, '2027-04-15' => true, '2027-04-16' => false, '2027-04-17' => true] as $date => $works) {
            $this->assertSame($works ? ['hrHead' => [sprintf(self::HR_LATE, 8)]] : [], $this->morning($date, 'performance.hr_entry_late'));
        }

        PerformanceEvaluation::query()->update(['hr_submitted_at' => now()]);
        $this->assertSame([], $this->morning('2027-04-18', 'performance.hr_entry_late'));
    }

    public function test_the_morning_costs_no_query_for_each_evaluation(): void
    {
        $this->started();
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->morning('2027-04-14', 'performance.entry_passed_up');

            return count(DB::getQueryLog());
        };
        // The first run warms the permission cache.
        $count();
        $all = $count();
        $this->submitted('manager', 'staff2', 'clerk2');

        $this->assertSame($count(), $all);
    }

    public function test_the_command_is_scheduled_at_eight(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(static fn ($event): bool => str_contains((string) $event->command, 'performance:daily'));

        $this->assertSame(['0 8 * * *', config('attendance.timezone')], [$event->expression, (string) $event->timezone]);
    }

    private function extend(PerformanceCycle $cycle, string $unit, string $dueOn): void
    {
        app(CycleDeadlines::class)->extend($cycle, $this->units[$unit]->id, $dueOn, 'إجازات', $this->accountOf($this->people['gm']));
    }
}
