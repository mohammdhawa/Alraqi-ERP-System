<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use App\Modules\HR\Models\JobTitle;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Services\PerformanceVersions;
use App\Modules\Performance\Support\Quarter;
use App\Modules\Performance\Support\Weights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Performance\Concerns\PerformanceFixtures;
use Tests\TestCase;

/** The weights by job title and quarter (evaluation design §6.1; plan F3–F5). */
class TemplateTest extends TestCase
{
    use PerformanceFixtures;
    use RefreshDatabase;

    private const MANAGE = 'performance.templates.manage';

    private const URL = '/api/performance/templates';

    private const CLOSED = 'بدأ إدخال دورة تعتمد هذه القيم، فلا تُعدَّل. أضف نسخة تسري من ربع لاحق.';

    /** Quality instead of safety: still 100. */
    private const OFFICE = [1 => 15, 2 => 10, 3 => 30, 4 => 25, 5 => 10, 6 => 5, 7 => 5, 8 => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPerformance();
        $this->actingAsUserWithPermissions([self::MANAGE]);
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformance();
        parent::tearDown();
    }

    private function default(): PerformanceTemplate
    {
        return PerformanceTemplate::where('is_default', true)->sole();
    }

    /** @return array<int, int> */
    private function weightsFor(?int $jobTitleId, int $year, int $quarter): array
    {
        return app(PerformanceVersions::class)->templateVersionFor($jobTitleId, new Quarter($year, $quarter))->weights();
    }

    public function test_the_default_template_is_there_after_migrating(): void
    {
        $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'القالب العام')
            ->assertJsonPath('data.0.is_default', true)
            ->assertJsonCount(1, 'data.0.versions')
            ->assertJsonPath('data.0.versions.0.effective_from', '2000-01-01')
            ->assertJsonPath('data.0.versions.0.current', true)
            ->assertJsonPath('data.0.versions.0.editable', true)
            ->assertJsonPath('data.0.versions.0.weights.3', 30);

        $this->assertSame(Weights::DEFAULT, $this->weightsFor(null, 2027, 1));
    }

    public function test_weights_must_sum_to_100(): void
    {
        $url = self::URL.'/'.$this->default()->id.'/versions';
        $post = fn (array $weights) => $this->postJson($url, ['year' => 2027, 'quarter' => 2, 'weights' => $weights]);
        $each = 'أدخل وزن كل معيار من المعايير الثمانية.';

        $post([3 => 29] + Weights::DEFAULT)->assertUnprocessable()
            ->assertJsonValidationErrors(['weights' => 'مجموع الأوزان يجب أن يساوي 100.']);
        $post(array_diff_key(Weights::DEFAULT, [8 => 0]))->assertUnprocessable()->assertJsonValidationErrors(['weights' => $each]);
        $post([1 => 12.5, 2 => 12.5] + Weights::DEFAULT)->assertUnprocessable()->assertJsonValidationErrors(['weights' => $each]);
        $post([1 => -5, 2 => 30] + Weights::DEFAULT)->assertUnprocessable()->assertJsonValidationErrors(['weights' => $each]);
        $post(['9' => 0] + Weights::DEFAULT)->assertUnprocessable()->assertJsonValidationErrors(['weights' => $each]);

        $post(self::OFFICE)->assertCreated();
    }

    public function test_a_version_holds_from_its_quarter(): void
    {
        $url = self::URL.'/'.$this->default()->id.'/versions';
        $body = ['year' => 2027, 'quarter' => 2, 'weights' => self::OFFICE];

        $this->postJson($url, $body)->assertCreated()->assertJsonPath('data.versions.0.effective_from', '2027-04-01');
        $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors(['quarter' => 'توجد نسخة تسري من هذا الربع.']);

        $this->assertSame(Weights::DEFAULT, $this->weightsFor(null, 2027, 1));
        $this->assertSame(self::OFFICE, $this->weightsFor(null, 2027, 2));
        $this->assertSame(self::OFFICE, $this->weightsFor(null, 2027, 4));
    }

    public function test_a_job_title_takes_its_own_template(): void
    {
        [$engineer, $driver] = [JobTitle::create(['name' => 'مهندس'])->id, JobTitle::create(['name' => 'سائق'])->id];

        $id = $this->postJson(self::URL, ['name' => 'مكتبي', 'job_title_ids' => [$engineer], 'weights' => self::OFFICE])
            ->assertCreated()
            ->assertJsonPath('data.is_default', false)
            ->assertJsonPath('data.job_titles.0.id', $engineer)
            ->assertJsonPath('data.versions.0.effective_from', '2000-01-01')
            ->json('data.id');

        $this->assertSame(self::OFFICE, $this->weightsFor($engineer, 2027, 1));
        $this->assertSame(Weights::DEFAULT, $this->weightsFor($driver, 2027, 1));
        $this->assertSame(Weights::DEFAULT, $this->weightsFor(null, 2027, 1));

        $this->postJson(self::URL, ['name' => 'ثانٍ', 'job_title_ids' => [$engineer], 'weights' => self::OFFICE])
            ->assertUnprocessable()->assertJsonValidationErrors(['job_title_ids' => 'هذا المسمى في قالب آخر.']);
        $this->postJson(self::URL, ['name' => 'مكتبي', 'weights' => self::OFFICE])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'يوجد قالب بهذا الاسم.']);
        // Its own titles are no conflict with itself.
        $this->patchJson(self::URL."/{$id}", ['name' => 'مكتبي', 'job_title_ids' => [$engineer, $driver]])
            ->assertOk()->assertJsonCount(2, 'data.job_titles');
        // The default serves everyone no template names: it takes no titles.
        $this->patchJson(self::URL.'/'.$this->default()->id, ['job_title_ids' => [$driver]])
            ->assertUnprocessable()->assertJsonValidationErrors(['job_title_ids' => 'القالب العام لكل مسمى ليس له قالب، فلا تُحدَّد له مسميات.']);

        $this->deleteJson(self::URL."/{$id}")->assertOk();
        $this->assertSame(Weights::DEFAULT, $this->weightsFor($engineer, 2027, 1));
        $this->deleteJson(self::URL.'/'.$this->default()->id)->assertUnprocessable()->assertJsonPath('message', 'لا يُحذف القالب العام.');
    }

    public function test_what_a_started_cycle_uses_is_closed(): void
    {
        $template = $this->default();
        $url = self::URL."/{$template->id}/versions";
        $first = $template->versions()->sole();
        $cycle = $this->cycle();

        // Open: the first version may be edited, never deleted.
        $this->patchJson("{$url}/{$first->id}", ['weights' => self::OFFICE])->assertOk()->assertJsonPath('data.versions.0.weights.8', 0);
        $this->deleteJson("{$url}/{$first->id}")->assertUnprocessable()->assertJsonPath('message', 'لا تُحذف النسخة الأولى.');

        $cycle->update(['status' => CycleStatus::Entry, 'entry_started_at' => now()]);

        $this->getJson(self::URL)->assertJsonPath('data.0.versions.0.editable', false);
        $this->patchJson("{$url}/{$first->id}", ['weights' => Weights::DEFAULT])->assertUnprocessable()->assertJsonPath('message', self::CLOSED);
        $this->postJson($url, ['year' => 2027, 'quarter' => 1, 'weights' => Weights::DEFAULT])->assertUnprocessable()->assertJsonPath('message', self::CLOSED);

        $second = $this->postJson($url, ['year' => 2027, 'quarter' => 2, 'weights' => Weights::DEFAULT])->assertCreated()->json('data.versions.0.id');
        $this->patchJson("{$url}/{$second}", ['weights' => self::OFFICE])->assertOk();
        $this->deleteJson("{$url}/{$second}")->assertOk();
        $this->assertSame(1, $template->versions()->count());
    }

    public function test_a_version_is_reached_through_its_own_template(): void
    {
        $other = $this->postJson(self::URL, ['name' => 'آخر', 'weights' => self::OFFICE])->assertCreated()->json('data.id');
        $version = $this->default()->versions()->sole();

        $this->patchJson(self::URL."/{$other}/versions/{$version->id}", ['weights' => self::OFFICE])->assertNotFound();
    }

    public function test_templates_need_the_permission(): void
    {
        $this->actingAsUserWithPermissions(['performance.cycles.manage']);

        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, [])->assertForbidden();
    }
}
