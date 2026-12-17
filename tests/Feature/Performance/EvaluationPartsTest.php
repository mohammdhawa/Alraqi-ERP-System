<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Performance\Support\PartCriteria;
use App\Modules\Performance\Support\Weights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Performance\Concerns\EntryFixtures;
use Tests\TestCase;

class EvaluationPartsTest extends TestCase
{
    use EntryFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** @return array{array<int, int>, array<int, int>} the manager's criteria and HR's */
    private function criteria(PerformanceEvaluation $evaluation): array
    {
        $values = static fn (EvaluationPart $part): array => array_map(static fn (Criterion $criterion): int => $criterion->value, PartCriteria::for($evaluation, $part));

        return [$values(EvaluationPart::Manager), $values(EvaluationPart::Hr)];
    }

    public function test_hr_manager_has_one_part(): void
    {
        $this->started();

        $hrHead = $this->evaluationOf('hrHead');
        $this->assertTrue($hrHead->whole);
        $this->assertSame($this->people['gm']->id, $hrHead->evaluator_id);
        $this->assertSame([[1, 2, 3, 4, 5, 6, 7, 8], []], $this->criteria($hrHead));
        $this->assertSame([[2, 3, 4, 5, 7, 8], [1, 2, 6]], $this->criteria($this->evaluationOf('staff')));
        $this->assertSame([$hrHead->id], PerformanceEvaluation::query()->where('whole', true)->pluck('id')->all());

        $hrHead->update(['manager_submitted_at' => now()]);
        $this->assertTrue(PartCriteria::complete($hrHead));
    }

    public function test_both_parts_complete_the_others(): void
    {
        $this->started();
        $staff = $this->evaluationOf('staff');

        $staff->update(['manager_submitted_at' => now()]);
        $this->assertFalse(PartCriteria::complete($staff));
        $staff->update(['hr_submitted_at' => now()]);
        $this->assertTrue(PartCriteria::complete($staff));
    }

    public function test_a_later_change_of_post_does_not_reshape_it(): void
    {
        $this->started();
        $this->units['hrp']->update(['manager_id' => null]);
        $this->units['hr']->update(['manager_id' => $this->people['headPerf']->id]);

        $this->assertTrue($this->evaluationOf('hrHead')->whole);
        $this->assertFalse($this->evaluationOf('headPerf')->whole);
    }

    public function test_a_weightless_criterion_is_asked_of_nobody(): void
    {
        PerformanceTemplateVersion::query()->update(Weights::columns([3 => 100] + array_fill(1, 8, 0)));
        $this->started();
        $staff = $this->evaluationOf('staff');

        $this->assertSame([[3], []], $this->criteria($staff));
        $staff->update(['manager_submitted_at' => now()]);
        $this->assertTrue(PartCriteria::complete($staff));
    }
}
