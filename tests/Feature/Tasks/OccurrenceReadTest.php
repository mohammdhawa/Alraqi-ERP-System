<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * An occurrence names its series and shows its files (tasks design §8; plan Q9).
 */
class OccurrenceReadTest extends TestCase
{
    use RefreshDatabase;
    use TaskFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTasks();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownTasks();
        parent::tearDown();
    }

    private function seriesWithFile(string $title = 'تقرير أسبوعي'): TaskSeries
    {
        $this->actingAsPerson($this->people['headA1']);
        $id = $this->postJson('/api/tasks/series', [
            'title' => $title, 'assignee_id' => $this->people['staff']->id, 'frequency' => 1, 'weekday' => 4,
            'starts_on' => '2027-03-15', 'attachments' => [UploadedFile::fake()->create('نموذج.pdf', 5, 'application/pdf')],
        ])->assertCreated()->json('data.id');

        return TaskSeries::findOrFail($id);
    }

    public function test_series_files_show_on_every_occurrence(): void
    {
        $series = $this->seriesWithFile();
        $other = $this->seriesWithFile('أخرى');
        $this->generateOn('2027-03-19');
        $file = $series->attachments()->sole();

        $this->actingAsPerson($this->people['staff']);

        foreach ($series->occurrences()->get() as $task) {
            $this->getJson("/api/tasks/{$task->id}")->assertOk()
                ->assertJsonPath('data.series.id', $series->id)
                ->assertJsonPath('data.series.frequency.value', 1)
                ->assertJsonPath('data.series.state', 'active')
                ->assertJsonFragment(['download_url' => "/api/tasks/{$task->id}/attachments/{$file->id}"]);
            $this->get("/api/tasks/{$task->id}/attachments/{$file->id}")->assertOk();
        }

        $this->assertCount(2, $series->occurrences()->get());
        $task = $series->occurrences()->first();
        $this->getJson("/api/tasks/{$task->id}/attachments/{$other->attachments()->sole()->id}")->assertNotFound();

        $this->actingAsPerson($this->people['headB']);
        $this->getJson("/api/tasks/{$task->id}/attachments/{$file->id}")->assertForbidden();
    }

    public function test_the_list_filters_by_series_and_the_row_names_it(): void
    {
        $series = $this->seriesWithFile();
        $this->generateOn('2027-03-19');
        $plain = $this->task($this->people['headA1'], $this->people['staff']);

        $this->actingAsPerson($this->people['headA1']);
        $this->getJson("/api/tasks?series_id={$series->id}")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.series_id', $series->id);

        $this->getJson("/api/tasks/{$plain->id}")->assertOk()
            ->assertJsonPath('data.series_id', null)
            ->assertJsonPath('data.series', null);
        $this->assertSame(3, Task::count());
    }
}
