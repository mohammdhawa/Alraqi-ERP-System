<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\NotIssuedReason;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\EvaluationRoute;
use App\Modules\Performance\Services\EvaluationSteps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Performance\Concerns\RouteFixtures;
use Tests\TestCase;

class EvaluationStepsTest extends TestCase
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

    private function holder(string $person): ?string
    {
        $evaluation = $this->evaluationOf($person);

        return $this->nameOf(app(EvaluationSteps::class)->holders(collect([$evaluation]))[$evaluation->id]);
    }

    private function settleAll(): void
    {
        app(EvaluationRoute::class)->settleAll();
    }

    /** @return array<string, array{string, EvaluationStatus, string}> */
    public static function routes(): array
    {
        return [
            'a section\'s staff'              => ['staff', EvaluationStatus::Review, 'headA'],
            'a section\'s head: above is gm'  => ['headA1', EvaluationStatus::Verification, 'hrHead'],
            'a division\'s head, by gm'       => ['headA', EvaluationStatus::Verification, 'hrHead'],
            'one filed under the board'       => ['headB', EvaluationStatus::Verification, 'hrHead'],
            'above is HR\'s manager'          => ['clerk1', EvaluationStatus::Verification, 'hrHead'],
            'evaluated by HR\'s manager'      => ['headPerf', EvaluationStatus::Verification, 'hrHead'],
            'HR\'s manager themself'          => ['hrHead', EvaluationStatus::Approval, 'gm'],
        ];
    }

    #[DataProvider('routes')]
    public function test_the_first_step_after_entry(string $person, EvaluationStatus $status, string $holder): void
    {
        $this->assertNull($this->holder($person));
        $this->complete($person);

        $this->assertSame([$status, $holder], [$this->statusOf($person), $this->holder($person)]);
    }

    public function test_skipped_steps_are_recorded(): void
    {
        $skipped = fn (string $person): array => $this->complete($person)->events
            ->where('type', PerformanceEventType::StepSkipped)->map(static fn ($event): string => $event->data['step'])->values()->all();

        $this->assertSame([], $skipped('staff'));
        $this->assertSame(['review'], $skipped('headA1'));
        $this->assertSame(['review', 'verification'], $skipped('hrHead'));
    }

    public function test_review_follows_whoever_submitted(): void
    {
        $this->today('2027-04-14');
        $this->submitPart('staff', EvaluationPart::Manager, $this->user('headA'));
        $this->complete('staff');

        $this->assertSame([EvaluationStatus::Verification, 'hrHead'], [$this->statusOf('staff'), $this->holder('staff')]);
    }

    public function test_whoever_entered_hrs_part_is_climbed_past(): void
    {
        $this->submitPart('staff', EvaluationPart::Hr, $this->user('clerk1'));
        $this->units['a']->update(['manager_id' => $this->people['clerk1']->id]);
        $this->complete('staff');

        // Above them is المدير العام, who decides at the end.
        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff'));
    }

    public function test_an_inactive_unit_and_a_closed_account_are_climbed_past(): void
    {
        $this->units['a']->update(['is_active' => false]);
        $this->complete('staff');
        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff'));

        $this->units['a']->update(['is_active' => true]);
        $this->user('headA')->update(['is_active' => false]);
        $this->complete('staff2');
        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff2'));
    }

    public function test_the_board_is_no_step(): void
    {
        $this->units['b']->update(['manager_id' => null]);
        $this->units['bod']->update(['manager_id' => $this->people['headB']->id]);
        $this->units['a1']->update(['parent_id' => $this->units['bod']->id]);
        $staff = $this->evaluationOf('staff');
        $staff->manager_submitted_by = $this->people['headA1']->id;

        $this->assertSame('gm', $this->nameOf(app(EvaluationSteps::class)->managerAbove(collect([$staff]))[$staff->id]));
    }

    public function test_a_submitter_who_left_the_post_is_reviewed_by_the_first_over_the_person(): void
    {
        $staff = $this->evaluationOf('staff');
        $staff->manager_submitted_by = $this->people['headA1']->id;
        $this->units['a1']->update(['manager_id' => $this->people['staff2']->id]);

        $this->assertSame('staff2', $this->nameOf(app(EvaluationSteps::class)->managerAbove(collect([$staff]))[$staff->id]));
    }

    public function test_a_changed_post_strands_nothing(): void
    {
        $this->complete('staff');
        $this->units['a']->update(['manager_id' => $this->people['staff2']->id]);
        $this->assertSame('staff2', $this->holder('staff'));
        $this->settleAll();
        $this->assertSame(EvaluationStatus::Review, $this->statusOf('staff'));

        $this->units['a']->update(['manager_id' => null]);
        $this->settleAll();
        $this->assertSame([EvaluationStatus::Verification, 'hrHead'], [$this->statusOf('staff'), $this->holder('staff')]);

        // A closed account is no vacancy.
        $this->user('hrHead')->update(['is_active' => false]);
        $this->settleAll();
        $this->assertSame(EvaluationStatus::Verification, $this->statusOf('staff'));

        $this->units['hr']->update(['manager_id' => null]);
        $this->settleAll();
        $this->assertSame([EvaluationStatus::Approval, 'gm'], [$this->statusOf('staff'), $this->holder('staff')]);
    }

    public function test_a_deleted_hrs_manager_leaves_the_post_vacant(): void
    {
        $this->people['hrHead']->delete();
        $this->complete('staff2');
        $this->units['a']->update(['manager_id' => null]);
        $this->settleAll();

        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('staff2'));
    }

    public function test_nobody_decides_their_own(): void
    {
        $this->complete('clerk2');
        $this->units['hr']->update(['manager_id' => $this->people['clerk2']->id]);
        $this->settleAll();

        $this->assertSame(EvaluationStatus::Approval, $this->statusOf('clerk2'));
    }

    public function test_one_who_became_general_manager_is_closed(): void
    {
        $this->units['b']->update(['manager_id' => null]);
        $this->units['ga']->update(['manager_id' => $this->people['headB']->id]);
        $this->settleAll();

        $headB = $this->evaluationOf('headB');
        $this->assertSame([EvaluationStatus::NotIssued, NotIssuedReason::NoManager], [$headB->status, $headB->not_issued_reason]);
        $this->assertSame(EvaluationStatus::Entry, $this->statusOf('staff'));
    }

    public function test_both_parts_already_in_move_on_by_the_daily_run(): void
    {
        $this->complete('staff')->update(['status' => EvaluationStatus::Entry]);
        $this->today('2027-04-05');

        $this->assertSame(1, app(EvaluationRoute::class)->settleAll());
        $this->assertSame(EvaluationStatus::Review, $this->statusOf('staff'));
        $this->assertSame('2027-04-05', $this->evaluationOf('staff')->status_since->timezone(config('attendance.timezone'))->toDateString());
        $this->assertSame(0, app(EvaluationRoute::class)->settleAll());
    }

    public function test_holders_cost_the_same_for_one_and_for_many(): void
    {
        $all = PerformanceEvaluation::query()->get()->each(function (PerformanceEvaluation $evaluation): void {
            $evaluation->status = EvaluationStatus::Review;
            $evaluation->manager_submitted_by = $evaluation->evaluator_id;
        });
        $cost = static function ($evaluations): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(EvaluationSteps::class)->holders($evaluations);

            return count(DB::getQueryLog());
        };

        $this->assertSame($cost($all->take(1)), $cost($all));
    }
}
