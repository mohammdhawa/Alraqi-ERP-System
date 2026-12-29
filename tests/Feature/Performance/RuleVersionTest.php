<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Services\PerformanceVersions;
use App\Modules\Performance\Support\PerformanceRules;
use App\Modules\Performance\Support\Quarter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** The company's thresholds and minimums by quarter (evaluation design §6.2). */
class RuleVersionTest extends TestCase
{
    use PerformanceFixtures;
    use RefreshDatabase;

    private const URL = '/api/performance/rules';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->actingAsUserWithPermissions(['performance.templates.manage']);
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $changes */
    private function rules(array $changes = []): array
    {
        return $changes + PerformanceRules::defaults()->toArray();
    }

    public function test_the_decided_rules_are_the_first_version(): void
    {
        $rules = app(PerformanceVersions::class)->ruleVersionFor(new Quarter(2027, 1))->rules();

        $this->assertEquals(PerformanceRules::defaults(), $rules);
        $this->assertSame([5 => 0, 4 => 1, 3 => 2, 2 => 4], $rules->absences);
        $this->assertSame([5 => 2, 4 => 5, 3 => 9, 2 => 15], $rules->lateness);
        $this->assertSame([5 => 95, 4 => 85, 3 => 70, 2 => 50], $rules->tasks);
        $this->assertSame([60, 60, 10, 5, 7], [
            $rules->minDayShare, $rules->minWeightShare, $rules->entryDays, $rules->reviewDays, $rules->reviewRequestDays,
        ]);

        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.effective_from', '2000-01-01')
            ->assertJsonPath('data.0.current', true)
            ->assertJsonPath('data.0.rules.min_day_share', 60)
            ->assertJsonPath('data.0.rules.tasks.5', 95);
    }

    public function test_thresholds_keep_their_order(): void
    {
        $post = fn (array $changes) => $this->postJson(self::URL, ['year' => 2027, 'quarter' => 2, 'rules' => $this->rules($changes)]);

        $post(['absences' => [5 => 0, 4 => 1, 3 => 1, 2 => 4]])->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.absences' => 'كل درجة أدنى تحتاج حداً أعلى من التي فوقها.']);
        $post(['tasks' => [5 => 95, 4 => 95, 3 => 70, 2 => 50]])->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.tasks' => 'كل درجة أدنى تحتاج نسبة أقل من التي فوقها.']);
        $post(['lateness' => [5 => 2, 4 => 5, 3 => 9]])->assertUnprocessable()->assertJsonValidationErrors('rules.lateness.2');
        $post(['tasks' => [5 => 101, 4 => 85, 3 => 70, 2 => 50]])->assertUnprocessable()->assertJsonValidationErrors('rules.tasks.5');
        $post(['min_day_share' => 0])->assertUnprocessable()->assertJsonValidationErrors('rules.min_day_share');
        $post(['min_weight_share' => 101])->assertUnprocessable()->assertJsonValidationErrors('rules.min_weight_share');
        $post(['entry_days' => 0])->assertUnprocessable()->assertJsonValidationErrors('rules.entry_days');
        $post(['review_days' => 61])->assertUnprocessable()->assertJsonValidationErrors('rules.review_days');

        $post(['min_day_share' => 70])->assertCreated()->assertJsonPath('data.effective_from', '2027-04-01');
        $versions = app(PerformanceVersions::class);
        $this->assertSame(60, $versions->ruleVersionFor(new Quarter(2027, 1))->rules()->minDayShare);
        $this->assertSame(70, $versions->ruleVersionFor(new Quarter(2027, 2))->rules()->minDayShare);
    }

    public function test_rules_follow_the_same_closing_rule(): void
    {
        $first = PerformanceRuleVersion::sole();
        $closed = 'بدأ إدخال دورة تعتمد هذه القيم، فلا تُعدَّل. أضف نسخة تسري من ربع لاحق.';

        $this->patchJson(self::URL."/{$first->id}", ['rules' => $this->rules(['entry_days' => 12])])
            ->assertOk()->assertJsonPath('data.rules.entry_days', 12);
        $this->deleteJson(self::URL."/{$first->id}")->assertUnprocessable()->assertJsonPath('message', 'لا تُحذف النسخة الأولى.');

        $this->cycle()->update(['status' => CycleStatus::Entry, 'entry_started_at' => now()]);

        $this->patchJson(self::URL."/{$first->id}", ['rules' => $this->rules()])->assertUnprocessable()->assertJsonPath('message', $closed);
        $this->postJson(self::URL, ['year' => 2027, 'quarter' => 1, 'rules' => $this->rules()])->assertUnprocessable()->assertJsonPath('message', $closed);
        $second = $this->postJson(self::URL, ['year' => 2027, 'quarter' => 2, 'rules' => $this->rules()])->assertCreated()->json('data.id');
        $this->postJson(self::URL, ['year' => 2027, 'quarter' => 2, 'rules' => $this->rules()])
            ->assertUnprocessable()->assertJsonValidationErrors(['quarter' => 'توجد نسخة تسري من هذا الربع.']);
        $this->deleteJson(self::URL."/{$second}")->assertOk();
    }
}
