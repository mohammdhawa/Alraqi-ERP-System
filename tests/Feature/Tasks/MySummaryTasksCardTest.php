<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Enums\TaskStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * The home screen's tasks card (tasks design §13 end).
 */
class MySummaryTasksCardTest extends TestCase
{
    use RefreshDatabase;
    use TaskFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTasks();
    }

    protected function tearDown(): void
    {
        $this->tearDownTasks();
        parent::tearDown();
    }

    public function test_the_card_counts_due_today_overdue_and_awaiting_review(): void
    {
        $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-15']);
        $this->task($this->people['headA1'], $this->people['staff'], ['due_date' => '2027-03-12'])
            ->forceFill(['status' => TaskStatus::InProgress])->save();
        $this->task($this->people['headA1'], $this->people['staff2'])
            ->forceFill(['status' => TaskStatus::Submitted])->save();

        $this->actingAsPerson($this->people['staff']);
        $this->getJson('/api/me/summary')->assertOk()
            ->assertJsonPath('data.tasks', ['due_today' => 1, 'overdue' => 1, 'awaiting_my_review' => 0]);

        $this->actingAsPerson($this->people['headA1']);
        $this->getJson('/api/me/summary')->assertOk()
            ->assertJsonPath('data.tasks', ['due_today' => 0, 'overdue' => 0, 'awaiting_my_review' => 1]);
    }

    public function test_a_person_without_tasks_reads_zeros(): void
    {
        $this->actingAsPerson($this->people['staffB']);

        $this->getJson('/api/me/summary')->assertOk()
            ->assertJsonPath('data.tasks', ['due_today' => 0, 'overdue' => 0, 'awaiting_my_review' => 0]);
    }
}
