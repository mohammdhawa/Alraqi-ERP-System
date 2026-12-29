<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Models\PerformanceCycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** A quarter's cycle until entry starts (evaluation design §7). */
class CycleTest extends TestCase
{
    use PerformanceFixtures;
    use RefreshDatabase;

    private const MANAGE = 'performance.cycles.manage';

    private const URL = '/api/performance/cycles';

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

    public function test_hr_opens_a_cycle_for_a_quarter(): void
    {
        $this->actingAsUserWithPermissions([self::MANAGE]);

        $this->postJson(self::URL, ['year' => 2027, 'quarter' => 1])->assertCreated()
            ->assertJsonPath('data.label', 'الربع الأول 2027')
            ->assertJsonPath('data.starts_on', '2027-01-01')
            ->assertJsonPath('data.ends_on', '2027-03-31')
            ->assertJsonPath('data.status', 1)
            ->assertJsonPath('data.status_label', 'مفتوحة')
            ->assertJsonPath('data.units', []);

        $this->postJson(self::URL, ['year' => 2027, 'quarter' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['quarter' => 'توجد دورة لهذا الربع.']);
        $this->postJson(self::URL, ['year' => 2027, 'quarter' => 5])->assertUnprocessable()->assertJsonValidationErrors('quarter');
        $this->postJson(self::URL, ['year' => 2025, 'quarter' => 1])->assertUnprocessable()->assertJsonValidationErrors('year');

        // Newest quarter first.
        $this->postJson(self::URL, ['year' => 2026, 'quarter' => 4])->assertCreated();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.0.quarter', 1)->assertJsonPath('data.1.quarter', 4);
    }

    public function test_a_cycle_may_cover_chosen_units_until_entry_starts(): void
    {
        $this->actingAsUserWithPermissions([self::MANAGE]);
        ['a' => $a, 'b' => $b] = $this->units;

        $id = $this->postJson(self::URL, ['year' => 2027, 'quarter' => 1, 'department_ids' => [$a->id]])
            ->assertCreated()->assertJsonPath('data.units.0.id', $a->id)->json('data.id');
        $this->patchJson(self::URL."/{$id}", ['department_ids' => [$a->id, $b->id]])->assertOk()->assertJsonCount(2, 'data.units');
        $this->patchJson(self::URL."/{$id}", ['department_ids' => []])->assertOk()->assertJsonPath('data.units', []);
        $this->patchJson(self::URL."/{$id}", ['department_ids' => [999999]])->assertUnprocessable();

        PerformanceCycle::findOrFail($id)->update(['status' => CycleStatus::Entry]);
        $message = 'بدأ إدخال هذه الدورة، فلا تُعدَّل ولا تُحذف.';
        $this->patchJson(self::URL."/{$id}", ['department_ids' => [$a->id]])->assertUnprocessable()->assertJsonPath('message', $message);
        $this->deleteJson(self::URL."/{$id}")->assertUnprocessable()->assertJsonPath('message', $message);

        PerformanceCycle::findOrFail($id)->update(['status' => CycleStatus::Open]);
        $this->deleteJson(self::URL."/{$id}")->assertOk();
        // Deleted, so the quarter may be opened again.
        $this->postJson(self::URL, ['year' => 2027, 'quarter' => 1])->assertCreated();
    }

    public function test_cycles_need_the_permission(): void
    {
        $id = $this->cycle()->id;
        $this->actingAsUserWithPermissions(['hr.employees.view']);

        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, ['year' => 2027, 'quarter' => 2])->assertForbidden();
        $this->getJson(self::URL."/{$id}")->assertForbidden();
        $this->patchJson(self::URL."/{$id}", [])->assertForbidden();
        $this->deleteJson(self::URL."/{$id}")->assertForbidden();
    }
}
