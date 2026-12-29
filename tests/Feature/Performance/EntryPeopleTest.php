<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Performance\Services\CycleDeadlines;
use App\Modules\Performance\Services\CycleReadiness;
use App\Modules\Performance\Services\EntryPeople;
use App\Modules\Performance\Support\Weights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

/** Who may enter which part. Entry is due on 2027-04-13. */
class EntryPeopleTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    private PerformanceCycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->scorer('clerk1');
        $this->scorer('clerk2');
        $this->cycle = $this->started();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** @return array<int, string> the fixture's people who may enter this part */
    private function entering(string $of, EvaluationPart $part = EvaluationPart::Manager): array
    {
        $evaluation = $this->evaluationOf($of);

        return array_values(array_filter(
            array_keys($this->people),
            fn (string $person): bool => app(EntryPeople::class)->mayEnter($evaluation, $part, $this->accountOf($this->people[$person])),
        ));
    }

    public function test_the_evaluator_enters_and_the_managers_above_only_once_late(): void
    {
        $this->today('2027-04-13');
        $this->assertSame(['headA1'], $this->entering('staff'));
        $this->assertSame(['headA'], $this->entering('headA1'));

        $this->today('2027-04-14');
        $this->assertSame(['gm', 'headA', 'headA1'], $this->entering('staff'));
        $this->assertSame(['gm', 'headA'], $this->entering('headA1'));
        $this->assertSame(['gm'], $this->entering('headA'));
        $this->assertSame(['gm'], $this->entering('hrHead'));
        $this->assertSame(['gm', 'hrHead', 'headPerf'], $this->entering('clerk1'));
    }

    public function test_an_extension_closes_the_take_over(): void
    {
        $this->today('2027-04-14');
        app(CycleDeadlines::class)->extend($this->cycle, $this->units['a']->id, '2027-04-20', 'إجازات', $this->accountOf($this->people['gm']));

        $this->assertSame(['headA1'], $this->entering('staff'));
        $this->assertSame(['gm', 'hrHead', 'headPerf'], $this->entering('clerk1'));
    }

    public function test_a_manager_filed_in_the_board_is_evaluated_by_the_general_manager(): void
    {
        $this->today('2027-04-14');
        $this->assertSame(['gm'], $this->entering('headB'));
    }

    public function test_the_boards_recorded_manager_takes_nothing_over(): void
    {
        $member = $this->person($this->units['bod']);
        $this->units['bod']->update(['manager_id' => $this->people['staff2']->id]);
        $row = $this->evaluationOf('headB')->replicate()->fill(['employee_id' => $member->id, 'department_id' => $this->units['bod']->id, 'division_id' => $this->units['bod']->id]);
        $row->save();
        $this->today('2027-04-14');

        $this->assertFalse(app(EntryPeople::class)->mayEnter($row, EvaluationPart::Manager, $this->accountOf($this->people['staff2'])));
    }

    public function test_a_new_holder_of_the_post_waits_for_the_deadline(): void
    {
        $this->today('2027-04-05');
        $this->units['a1']->update(['manager_id' => $this->people['staff2']->id]);
        $this->assertSame(['headA1'], $this->entering('staff'));

        $this->today('2027-04-14');
        $this->assertSame(['gm', 'headA', 'headA1', 'staff2'], $this->entering('staff'));
        $this->assertSame(['gm', 'headA'], $this->entering('headA1'));
        $this->assertSame(['gm', 'headA', 'headA1'], $this->entering('staff2'));
    }

    public function test_who_enters_hrs_part(): void
    {
        $this->scorer('hrHead');
        $this->scorer('headA1');
        $hr = EvaluationPart::Hr;

        $this->assertSame(['clerk1', 'clerk2'], $this->entering('staff', $hr));
        $this->assertSame(['headA1', 'clerk2'], $this->entering('clerk1', $hr));
        $this->assertSame([], $this->entering('hrHead', $hr));

        $this->scorer('headPerf', $this->units['a']);
        $this->assertSame(['headPerf', 'clerk1', 'clerk2'], $this->entering('staff', $hr));
        $this->assertSame(['headA1', 'clerk1', 'clerk2'], $this->entering('headB', $hr));
    }

    public function test_the_administrators_bypass_enters_nothing(): void
    {
        $account = $this->accountOf($this->people['headPerf']);
        $account->roles()->attach(Role::where('name', User::SUPER_ADMIN_ROLE)->value('id'));
        PermissionCache::flush();

        $this->assertTrue($account->fresh()->isSuperAdmin());
        $this->assertSame(['clerk1', 'clerk2'], $this->entering('staff', EvaluationPart::Hr));
        $this->assertNotContains($account->id, app(EntryPeople::class)->scorers()->modelKeys());
    }

    public function test_nobody_enters_both_parts(): void
    {
        $this->scorer('headA');
        $staff = $this->evaluationOf('staff');
        $staff->update(['hr_submitted_by' => $this->people['headA']->id, 'hr_submitted_at' => now()]);
        $this->today('2027-04-14');
        $this->assertSame(['gm', 'headA1'], $this->entering('staff'));

        $staff->update(['hr_submitted_by' => null, 'hr_submitted_at' => null, 'manager_submitted_by' => $this->people['headA']->id, 'manager_submitted_at' => now()]);
        $this->assertSame(['clerk1', 'clerk2'], $this->entering('staff', EvaluationPart::Hr));
    }

    public function test_a_manager_over_them_never_has_hrs_part(): void
    {
        // Once late, headA may enter the manager's part: they must not have read HR's.
        $this->scorer('headA');
        foreach (['2027-04-13', '2027-04-14'] as $date) {
            $this->today($date);
            foreach (['headA1', 'staff'] as $theirs) {
                $this->assertSame(['clerk1', 'clerk2'], $this->entering($theirs, EvaluationPart::Hr));
            }
            $this->assertSame(['headA', 'clerk1', 'clerk2'], $this->entering('headB', EvaluationPart::Hr));
        }

        // So a manager with the permission leaves their own people without a scorer.
        foreach (['clerk1', 'clerk2'] as $clerk) {
            $this->accountOf($this->people[$clerk])->update(['is_active' => false]);
        }
        $unscored = array_column(app(CycleReadiness::class)->for($this->cycle)['settle']['without_scorer'], 'id');
        $this->assertEqualsCanonicalizing(array_map(fn (string $person): int => $this->people[$person]->id, ['headA', 'headA1', 'staff', 'staff2']), $unscored);
    }

    public function test_whoever_submitted_a_part_reads_it_still(): void
    {
        $staff = $this->evaluationOf('staff');
        $headB = $this->accountOf($this->people['headB']);
        $this->assertFalse(app(EntryPeople::class)->mayRead($staff, EvaluationPart::Manager, $headB));

        $staff->update(['manager_submitted_by' => $this->people['headB']->id]);
        $this->assertTrue(app(EntryPeople::class)->mayRead($staff, EvaluationPart::Manager, $headB));
        $this->assertFalse(app(EntryPeople::class)->mayRead($staff, EvaluationPart::Hr, $headB));
    }

    public function test_an_unasked_part_is_nobodys(): void
    {
        PerformanceTemplateVersion::query()->update(Weights::columns([3 => 100] + array_fill(1, 8, 0)));

        $this->assertSame([], $this->entering('staff', EvaluationPart::Hr));
        $this->assertSame(['headA1'], $this->entering('staff'));
    }

    public function test_the_query_and_the_rule_agree(): void
    {
        $this->evaluationOf('staff2')->update(['status' => EvaluationStatus::NotIssued]);
        $people = app(EntryPeople::class);

        foreach (['2027-04-13', '2027-04-14'] as $date) {
            $this->today($date);
            foreach ($this->people as $person) {
                foreach (EvaluationPart::cases() as $part) {
                    $account = $this->accountOf($person);
                    $ruled = PerformanceEvaluation::query()->where('status', EvaluationStatus::Entry)->orderBy('id')->get()
                        ->filter(static fn (PerformanceEvaluation $evaluation): bool => $people->mayEnter($evaluation, $part, $account))->pluck('id')->values()->all();

                    $this->assertSame($ruled, $people->enterable($account, $part)->orderBy('id')->pluck('id')->all());
                }
            }
        }
    }

    public function test_an_account_of_nobody_enters_nothing(): void
    {
        $account = $this->grant(User::factory()->create(['employee_id' => null]), 'performance.evaluations.score');

        $this->assertFalse(app(EntryPeople::class)->mayEnter($this->evaluationOf('staff'), EvaluationPart::Hr, $account));
        $this->assertSame(0, app(EntryPeople::class)->enterable($account, EvaluationPart::Hr)->count());
        $this->assertNotContains($account->id, app(EntryPeople::class)->scorers()->modelKeys());
    }

    public function test_readiness_lists_who_has_no_scorer(): void
    {
        $unscored = function (): array {
            return array_column(app(CycleReadiness::class)->for($this->cycle)['settle']['without_scorer'], 'id');
        };
        $this->assertSame([], $unscored());

        $this->accountOf($this->people['clerk2'])->update(['is_active' => false]);
        $this->assertSame([$this->people['clerk1']->id], $unscored());

        $this->accountOf($this->people['clerk1'])->update(['is_active' => false]);
        $everyone = collect($this->people)->except(['gm', 'hrHead'])->pluck('id')->sort()->values()->all();
        $this->assertSame($everyone, $unscored());
    }
}
