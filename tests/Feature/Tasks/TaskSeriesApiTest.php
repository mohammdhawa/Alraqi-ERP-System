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
 * The series API (tasks design §8, §13; plan Q9, Q10, E2, E6–E8).
 */
class TaskSeriesApiTest extends TestCase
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

    private function pdf(string $name = 'نموذج.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 5, 'application/pdf');
    }

    /** @param array<string, mixed> $input */
    private function create(array $input = []): int
    {
        $this->actingAsPerson($this->people['headA1']);

        return (int) $this->postJson('/api/tasks/series', $input + [
            'title' => 'تقرير أسبوعي', 'assignee_id' => $this->people['staff']->id,
            'frequency' => 1, 'weekday' => 4, 'starts_on' => '2027-03-15',
        ])->assertCreated()->json('data.id');
    }

    public function test_a_manager_creates_a_series_and_its_first_occurrence_appears(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $this->postJson('/api/tasks/series', [
            'title' => 'تقرير أسبوعي', 'assignee_id' => $this->people['staff']->id, 'priority' => 3,
            'frequency' => 1, 'weekday' => 4, 'starts_on' => '2027-03-15', 'attachments' => [$this->pdf()],
        ])->assertCreated()
            ->assertJsonPath('message', 'تم إنشاء المهمة المتكررة.')
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.frequency.label', 'أسبوعية')
            ->assertJsonPath('data.last_generated_due', '2027-03-18')
            ->assertJsonPath('data.next_due', '2027-03-25')
            ->assertJsonPath('data.occurrences_count', 1)
            ->assertJsonPath('data.assignee.id', $this->people['staff']->id)
            ->assertJsonPath('data.abilities.can_edit', true)
            ->assertJsonCount(1, 'data.attachments');

        $task = Task::where('assignee_id', $this->people['staff']->id)->sole();
        $this->assertNotNull($task->series_id);
        $this->assertSame(3, $task->priority->value);
        $this->assertSame(['task.assigned'], $this->notificationsOf($this->people['staff']));
    }

    public function test_daily_and_bad_schedules_are_refused(): void
    {
        $this->actingAsPerson($this->people['headA1']);
        $base = ['title' => 'x', 'assignee_id' => $this->people['staff']->id, 'starts_on' => '2027-03-15'];

        $this->postJson('/api/tasks/series', $base + ['frequency' => 3])->assertUnprocessable()
            ->assertJsonValidationErrors(['frequency' => 'التكرار أسبوعي أو شهري فقط.']);
        $this->postJson('/api/tasks/series', $base + ['frequency' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors(['weekday' => 'حدد يوم الأسبوع.']);
        $this->postJson('/api/tasks/series', $base + ['frequency' => 1, 'weekday' => 7])->assertUnprocessable()
            ->assertJsonValidationErrors(['weekday' => 'يوم الأسبوع غير صالح.']);
        $this->postJson('/api/tasks/series', $base + ['frequency' => 2, 'day_of_month' => 5, 'weekday' => 4])->assertUnprocessable()
            ->assertJsonValidationErrors(['weekday' => 'لا يُحدد يوم الأسبوع لتكرار شهري.']);
        $this->postJson('/api/tasks/series', $base + ['frequency' => 1, 'weekday' => 4, 'day_of_month' => 5])->assertUnprocessable()
            ->assertJsonValidationErrors(['day_of_month' => 'لا يُحدد يوم الشهر لتكرار أسبوعي.']);
        $this->postJson('/api/tasks/series', $base + ['frequency' => 2])->assertUnprocessable()
            ->assertJsonValidationErrors(['day_of_month' => 'حدد يوم الشهر.']);
        $this->postJson('/api/tasks/series', $base + ['frequency' => 2, 'day_of_month' => 32])->assertUnprocessable()
            ->assertJsonValidationErrors(['day_of_month' => 'يوم الشهر بين 1 و31.']);
        $this->postJson('/api/tasks/series', ['starts_on' => '2027-03-14'] + $base + ['frequency' => 1, 'weekday' => 4])->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_on' => 'لا يمكن أن يبدأ التكرار قبل اليوم.']);
        $this->postJson('/api/tasks/series', $base + ['frequency' => 1, 'weekday' => 4, 'ends_on' => '2027-03-14'])->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_on' => 'تاريخ الانتهاء قبل تاريخ البدء.']);
        $this->postJson('/api/tasks/series', ['assignee_id' => $this->people['staffB']->id] + $base + ['frequency' => 1, 'weekday' => 4])
            ->assertForbidden()->assertJsonPath('message', 'لا يمكنك إسناد مهمة إلى هذا الموظف.');

        $this->assertSame(0, TaskSeries::count());
    }

    public function test_an_edit_leaves_generated_occurrences_alone(): void
    {
        $id = $this->create();

        $this->patchJson("/api/tasks/series/{$id}", ['title' => 'جديد', 'frequency' => 1, 'weekday' => 1])->assertOk()
            ->assertJsonPath('message', 'تم تعديل المهمة المتكررة.')
            ->assertJsonPath('data.title', 'جديد')
            ->assertJsonPath('data.next_due', '2027-03-22');

        $this->assertSame('تقرير أسبوعي', Task::where('original_due_date', '2027-03-18')->sole()->title);
        $this->generateOn('2027-03-16');
        $this->assertSame('جديد', Task::where('original_due_date', '2027-03-22')->sole()->title);
    }

    public function test_the_assignee_and_start_cannot_be_changed(): void
    {
        $id = $this->create();

        $this->patchJson("/api/tasks/series/{$id}", ['assignee_id' => $this->people['staff2']->id])->assertUnprocessable()
            ->assertJsonValidationErrors(['assignee_id' => 'لا يتغير المنفّذ؛ أوقف التكرار وأنشئ غيره.']);
        $this->patchJson("/api/tasks/series/{$id}", ['starts_on' => '2027-03-20'])->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_on' => 'لا يتغير تاريخ البدء.']);

        $this->actingAsPerson($this->people['headA']);
        $this->patchJson("/api/tasks/series/{$id}", ['title' => 'x'])->assertForbidden();
    }

    public function test_the_assigner_or_the_general_manager_stops_and_nothing_more_is_made(): void
    {
        $id = $this->create();

        $this->actingAsPerson($this->people['headA']);
        $this->postJson("/api/tasks/series/{$id}/stop")->assertForbidden();

        $this->actingAsPerson($this->people['gm']);
        $this->postJson("/api/tasks/series/{$id}/stop")->assertOk()
            ->assertJsonPath('message', 'تم إيقاف المهمة المتكررة.')
            ->assertJsonPath('data.state', 'stopped')
            ->assertJsonPath('data.stopped_by.id', $this->people['gm']->id)
            ->assertJsonPath('data.stop_reason', null)
            ->assertJsonPath('data.next_due', null);

        $this->assertSame(1, Task::where('series_id', $id)->whereNull('cancelled_at')->count());
        $this->generateOn('2027-03-19');
        $this->assertSame(1, Task::where('series_id', $id)->count());

        $this->postJson("/api/tasks/series/{$id}/stop")->assertUnprocessable()->assertJsonPath('message', 'هذا التكرار متوقف.');
        $this->actingAsPerson($this->people['headA1']);
        $this->patchJson("/api/tasks/series/{$id}", ['title' => 'x'])->assertUnprocessable()->assertJsonPath('message', 'هذا التكرار متوقف.');
    }

    public function test_who_sees_series(): void
    {
        $id = $this->create();
        $this->postJson("/api/tasks/series/{$this->create(['title' => 'أخرى'])}/stop")->assertOk();

        foreach (['headA1', 'headA', 'gm'] as $key) {
            $this->actingAsPerson($this->people[$key]);
            $this->getJson("/api/tasks/series/{$id}")->assertOk();
        }

        foreach (['staff', 'headB'] as $key) {
            $this->actingAsPerson($this->people[$key]);
            $this->getJson("/api/tasks/series/{$id}")->assertForbidden()->assertJsonPath('message', 'لا يمكنك الاطلاع على هذا التكرار.');
        }

        $this->getJson('/api/tasks/series')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAsPerson($this->people['headA1']);
        $this->getJson('/api/tasks/series?view=assigned_by_me')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/tasks/series?state=stopped')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'أخرى');

        $this->actingAsPerson($this->people['headA']);
        $this->getJson('/api/tasks/series?view=unit')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/tasks/series?view=assigned_by_me')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_series_files_are_added_and_removed_by_the_assigner(): void
    {
        $id = $this->create(['attachments' => [$this->pdf()]]);
        $other = $this->create(['title' => 'أخرى', 'attachments' => [$this->pdf('أخرى.pdf')]]);

        $this->postJson("/api/tasks/series/{$id}/attachments", ['attachments' => [$this->pdf('ثان.pdf')]])->assertOk()
            ->assertJsonPath('message', 'تم تحديث مرفقات المهمة المتكررة.')
            ->assertJsonCount(2, 'data.attachments');

        $first = TaskSeries::findOrFail($id)->attachments()->first();
        $this->get("/api/tasks/series/{$id}/attachments/{$first->id}")->assertOk();
        $this->deleteJson("/api/tasks/series/{$id}/attachments/{$first->id}")->assertOk()->assertJsonCount(1, 'data.attachments');

        $foreign = TaskSeries::findOrFail($other)->attachments()->first();
        $this->getJson("/api/tasks/series/{$id}/attachments/{$foreign->id}")->assertNotFound();
        $this->deleteJson("/api/tasks/series/{$id}/attachments/{$foreign->id}")->assertNotFound();

        $this->actingAsPerson($this->people['headA']);
        $this->postJson("/api/tasks/series/{$id}/attachments", ['attachments' => [$this->pdf()]])->assertForbidden();
    }

    public function test_a_series_with_no_date_left_has_ended(): void
    {
        $ended = $this->create(['ends_on' => '2027-03-20']);
        $this->create(['title' => 'أخرى']);

        $this->getJson("/api/tasks/series/{$ended}")->assertOk()
            ->assertJsonPath('data.state', 'ended')
            ->assertJsonPath('data.next_due', null);
        $this->getJson('/api/tasks/series?state=ended')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ended);
        $this->getJson('/api/tasks/series?state=active')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'أخرى');
    }

    public function test_a_weekday_without_its_frequency_is_refused_not_ignored(): void
    {
        $id = $this->create();

        $this->patchJson("/api/tasks/series/{$id}", ['weekday' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors(['frequency' => 'حدد التكرار مع يوم الأسبوع أو يوم الشهر.']);
        $this->patchJson("/api/tasks/series/{$id}", ['day_of_month' => 5])->assertUnprocessable()
            ->assertJsonValidationErrors(['frequency' => 'حدد التكرار مع يوم الأسبوع أو يوم الشهر.']);

        $this->assertSame(4, TaskSeries::findOrFail($id)->weekday);
    }

    public function test_an_edit_never_gives_a_second_occurrence_in_the_same_week(): void
    {
        $id = $this->create();

        $this->patchJson("/api/tasks/series/{$id}", ['frequency' => 1, 'weekday' => 5])->assertOk()
            ->assertJsonPath('data.next_due', '2027-03-26')
            ->assertJsonPath('data.occurrences_count', 1);

        $this->generateOn('2027-03-20');
        $this->assertSame(['2027-03-18', '2027-03-26'], Task::where('series_id', $id)->orderBy('original_due_date')->pluck('original_due_date')->map->toDateString()->all());
    }
}
