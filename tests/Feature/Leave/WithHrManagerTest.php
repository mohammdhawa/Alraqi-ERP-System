<?php

declare(strict_types=1);

namespace Tests\Feature\Leave;

use App\Modules\Approvals\Enums\ApprovalStatus;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Leave\Concerns\LeaveFixtures;
use Tests\TestCase;

/** `with_hr` on the general approvals list: what waits for HR's manager now (HR's home, its design §5). */
class WithHrManagerTest extends TestCase
{
    use LeaveFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-15 09:00:00');
        $this->buildLeaveTree();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function file(Employee $employee): Approval
    {
        $this->actingAsPerson($employee);
        $this->postJson('/api/me/leave-requests', [
            'leave_type_id' => $this->type('annual')->id, 'start_date' => '2026-06-21', 'end_date' => '2026-06-22',
        ])->assertCreated();

        return Approval::query()->latest('id')->firstOrFail();
    }

    private function approve(Approval $approval, Employee $by): void
    {
        $this->actingAsPerson($by);
        $step = $approval->steps()->where('approver_id', $by->id)->sole();
        $this->postJson("/api/approvals/{$approval->id}/steps/{$step->id}/approve")->assertOk();
    }

    /** @return list<int> */
    private function withHr(string $query = 'with_hr=1', ScopeType $scope = ScopeType::Company, ?int $unit = null): array
    {
        $this->actingAsScopedUser(['approvals.view'], $scope, $unit);

        return array_column($this->getJson('/api/approvals?'.$query)->assertOk()->json('data'), 'id');
    }

    public function test_only_what_is_with_hr_now(): void
    {
        $approval = $this->file($this->people['staff']);
        $this->assertSame([], $this->withHr());
        $this->assertSame([$approval->id], $this->withHr('with_hr=0'));

        $this->approve($approval, $this->people['headA']);
        $this->assertSame([$approval->id], $this->withHr());
        $this->assertSame([$approval->id], $this->withHr('with_hr=1&subject_type=leave_request'));
        $this->assertSame([], $this->withHr('with_hr=1&subject_type=administrative_request'));
        $this->assertSame([$approval->id], $this->withHr(scope: ScopeType::Unit, unit: $this->units['a']->id));
        $this->assertSame([], $this->withHr(scope: ScopeType::Unit, unit: $this->units['b']->id));

        $this->approve($approval, $this->people['hrHead']);
        $this->assertSame(ApprovalStatus::Approved, $approval->refresh()->status);
        $this->assertSame([], $this->withHr());
        $this->assertSame([], $this->withHr('with_hr=1&status=2'));
    }

    public function test_it_follows_the_post(): void
    {
        $this->approve($approval = $this->file($this->people['staff']), $this->people['headA']);

        $this->units['hr']->update(['manager_id' => $this->people['hrStaff']->id]);
        $this->assertSame([], $this->withHr());

        $approval->steps()->where('approver_id', $this->people['hrHead']->id)->sole()->update(['approver_id' => $this->people['hrStaff']->id]);
        $this->assertSame([$approval->id], $this->withHr());
    }

    public function test_a_vacant_post_has_nothing(): void
    {
        $this->approve($this->file($this->people['staff']), $this->people['headA']);
        $this->units['hr']->update(['manager_id' => null]);

        $this->assertSame([], $this->withHr());
    }

    public function test_reassigned_away_is_not_with_hr(): void
    {
        $this->approve($approval = $this->file($this->people['staff']), $this->people['headA']);
        $approval->steps()->where('approver_id', $this->people['hrHead']->id)->sole()->update(['approver_id' => $this->people['gm']->id]);

        $this->assertSame([], $this->withHr());
    }

    public function test_a_bad_value_is_refused(): void
    {
        $this->actingAsScopedUser(['approvals.view'], ScopeType::Company);

        $this->getJson('/api/approvals?with_hr=maybe')->assertUnprocessable()->assertJsonValidationErrors('with_hr');
    }
}
