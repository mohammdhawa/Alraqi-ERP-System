<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\EmployeeStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Tasks\Concerns\TaskFixtures;
use Tests\TestCase;

/**
 * GET /api/tasks/collaborators/search — a manager finds a collaborator in any
 * unit (API doc §22.2; tasks piece 5, Q18).
 */
class CollaboratorSearchTest extends TestCase
{
    use RefreshDatabase;
    use TaskFixtures;

    private const URL = '/api/tasks/collaborators/search?';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTasks();
        $this->people['staffB']->update(['first_name' => 'مروان', 'middle_name' => 'سليم', 'last_name' => 'القدسي']);
    }

    protected function tearDown(): void
    {
        $this->tearDownTasks();
        parent::tearDown();
    }

    /**
     * @return array<int, int>
     */
    private function found(string $search): array
    {
        return array_column($this->getJson(self::URL.http_build_query(['search' => $search]))->assertOk()->json('data'), 'id');
    }

    public function test_a_manager_finds_someone_in_another_unit(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $rows = $this->getJson(self::URL.http_build_query(['search' => 'مروان']))->assertOk()->assertJsonPath('meta.per_page', 20)->json('data');

        $this->assertSame([[
            'id'              => $this->people['staffB']->id,
            'full_name'       => $this->people['staffB']->refresh()->full_name,
            'employee_number' => $this->people['staffB']->employee_number,
            'department'      => ['id' => $this->units['b']->id, 'name' => 'إدارة ب'],
        ]], $rows);
    }

    public function test_two_words_match_two_name_parts(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame([$this->people['staffB']->id], $this->found('مروان  القدسي'));
        $this->assertSame([], $this->found('مروان الحلبي'));
    }

    public function test_the_number_matches(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame([$this->people['staffB']->id], $this->found((string) $this->people['staffB']->employee_number));
    }

    public function test_leaves_out_the_caller_the_suspended_and_those_without_an_active_account(): void
    {
        foreach (['headA1', 'staff', 'staff2', 'headB'] as $key) {
            $this->people[$key]->update(['last_name' => 'الموحد']);
        }
        $this->people['staff']->update(['status' => EmployeeStatus::Suspended]);
        $this->accountOf($this->people['staff2'])->update(['is_active' => false]);
        $this->actingAsPerson($this->people['headA1']);

        $this->assertSame([$this->people['headB']->id], $this->found('الموحد'));
    }

    public function test_one_character_or_spaces_is_refused(): void
    {
        $this->actingAsPerson($this->people['headA1']);

        foreach (['', 'م', '   ', ' م '] as $search) {
            $this->getJson(self::URL.http_build_query(['search' => $search]))->assertUnprocessable()
                ->assertJsonPath('errors.search.0', 'اكتب حرفين على الأقل للبحث.');
        }

        $this->getJson(self::URL.http_build_query(['search' => str_repeat('a', 101)]))->assertUnprocessable()
            ->assertJsonPath('errors.search.0', 'نص البحث لا يزيد على 100 حرف.');
    }

    public function test_someone_who_manages_no_unit_is_refused(): void
    {
        $this->actingAsPerson($this->people['staff']);

        $this->getJson(self::URL.http_build_query(['search' => 'مروان']))->assertForbidden()
            ->assertJsonPath('message', 'لا تملك صلاحية هذا الإجراء على هذه المهمة.');
    }

    public function test_an_account_with_no_employee_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create(['employee_id' => null]));

        $this->getJson(self::URL.http_build_query(['search' => 'مروان']))->assertForbidden();
    }

    public function test_everyone_found_is_accepted_as_a_collaborator(): void
    {
        foreach ($this->people as $person) {
            $person->update(['last_name' => 'الموحد']);
        }
        $task = $this->task($this->people['headA1'], $this->people['staff']);
        $this->actingAsPerson($this->people['headA1']);

        $ids = array_values(array_diff($this->found('الموحد'), [$this->people['staff']->id]));
        $this->assertCount(5, $ids);

        $this->postJson("/api/tasks/{$task->id}/collaborators", ['employee_ids' => $ids])->assertOk()
            ->assertJsonCount(5, 'data.collaborators');
    }
}
