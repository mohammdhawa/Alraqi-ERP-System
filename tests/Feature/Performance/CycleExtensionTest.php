<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceCycleExtension;
use App\Modules\Performance\Services\CycleDeadlines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** Extending entry for one division or all, with a reason (evaluation design §9.5; plan F11). Entry is due 2027-04-13. */
class CycleExtensionTest extends TestCase
{
    use PerformanceFixtures;
    use RefreshDatabase;

    private PerformanceCycle $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->actingAsUserWithPermissions(['performance.cycles.manage']);
        $this->cycle = $this->cycle();
        $this->postJson("/api/performance/cycles/{$this->cycle->id}/start")->assertOk();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function extend(?string $unit, string $dueOn, ?string $reason = 'إجازة المدير'): TestResponse
    {
        return $this->postJson("/api/performance/cycles/{$this->cycle->id}/extensions", array_filter([
            'department_id' => $unit === null ? null : $this->units[$unit]->id, 'due_on' => $dueOn, 'reason' => $reason,
        ]));
    }

    private function due(?string $unit): string
    {
        return app(CycleDeadlines::class)->dueOn($this->cycle->fresh(), $unit === null ? null : $this->units[$unit]->id);
    }

    public function test_hr_extends_for_one_division_or_all(): void
    {
        $this->assertSame('2027-04-13', $this->due('a'));

        $this->extend('a', '2027-04-20')->assertOk()
            ->assertJsonPath('message', 'تم تمديد المهلة.')
            ->assertJsonPath('data.progress.divisions.0.due_on', '2027-04-20')
            ->assertJsonPath('data.extensions.0.division.id', $this->units['a']->id)
            ->assertJsonPath('data.extensions.0.reason', 'إجازة المدير');
        $this->assertSame(['2027-04-20', '2027-04-13'], [$this->due('a'), $this->due('b')]);

        $this->extend(null, '2027-04-16')->assertOk()->assertJsonPath('data.extensions.0.division', null);
        $this->assertSame(['2027-04-20', '2027-04-16', '2027-04-16'], [$this->due('a'), $this->due('b'), $this->due(null)]);
        $this->assertNotNull(PerformanceCycleExtension::first()->created_by);
    }

    public function test_an_extension_only_lengthens(): void
    {
        $later = 'التاريخ الجديد يجب أن يكون بعد المهلة الحالية.';

        $this->extend('a', '2027-04-13')->assertUnprocessable()->assertJsonValidationErrors(['due_on' => $later]);
        $this->extend('a', '2027-04-20')->assertOk();
        $this->extend('a', '2027-04-18')->assertUnprocessable()->assertJsonValidationErrors(['due_on' => $later]);
        // For all, against the cycle's own deadline: A keeps its later one.
        $this->extend(null, '2027-04-13')->assertUnprocessable()->assertJsonValidationErrors(['due_on' => $later]);
        $this->extend(null, '2027-04-15')->assertOk();
        $this->extend(null, '2027-04-14')->assertUnprocessable()->assertJsonValidationErrors(['due_on' => $later]);
    }

    public function test_a_passed_deadline_is_extended_to_a_coming_day(): void
    {
        $this->today('2027-04-25');

        $this->extend('a', '2027-04-24')->assertUnprocessable()->assertJsonValidationErrors('due_on');
        $this->extend('a', '2027-04-25')->assertOk();
    }

    /** Nothing shortens a deadline, so a mistyped year would end the hand-over for good. */
    public function test_an_extension_reaches_sixty_days_at_most(): void
    {
        $this->extend('a', '2037-04-20')->assertUnprocessable()
            ->assertJsonValidationErrors(['due_on' => 'لا تُمدَّد المهلة أكثر من 60 يوماً من اليوم.']);
        // 2027-04-03 + 60 days.
        $this->extend('a', '2027-06-03')->assertUnprocessable();
        $this->extend('a', '2027-06-02')->assertOk();
    }

    public function test_an_extension_needs_a_reason_and_a_division_of_the_cycle(): void
    {
        $this->extend('a', '2027-04-20', reason: null)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->extend('a1', '2027-04-20')->assertUnprocessable()
            ->assertJsonValidationErrors(['department_id' => 'لا تقييمات لهذه الإدارة في الدورة.']);
        $this->extend('bod', '2027-04-20')->assertUnprocessable()->assertJsonValidationErrors('department_id');
    }

    public function test_only_a_cycle_in_entry_is_extended(): void
    {
        foreach ([CycleStatus::Open, CycleStatus::Completed] as $status) {
            $this->cycle->fresh()->update(['status' => $status]);
            $this->extend(null, '2027-04-20')->assertUnprocessable()->assertJsonPath('message', 'هذه الدورة ليست في مرحلة الإدخال.');
        }
    }
}
