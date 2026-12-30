<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAssignment;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Services\SeparationClosing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/** Who is told of a leaving, and what (end-of-service design §8). */
class SeparationNotificationsTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private User $gm;

    private Department $unit;

    private Employee $head;

    private Employee $employee;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gm = $this->gm();
        $this->unit = $this->unit('إدارة المشاريع');
        $this->head = $this->leaver(['department_id' => $this->unit->id]);
        $this->unit->update(['manager_id' => $this->head->id]);
        $this->employee = $this->leaver(['department_id' => $this->unit->id, 'first_name' => 'أحمد', 'middle_name' => null, 'last_name' => 'سعيد']);
        $this->hr = $this->hr();
    }

    private function send(array $with = [], ?Employee $employee = null): void
    {
        Sanctum::actingAs($this->hr);
        $employee ??= $this->employee;
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(30), ...$with])->assertCreated();
    }

    private function decide(string $what, array $with = []): void
    {
        Sanctum::actingAs($this->gm);
        $step = ApprovalStep::query()->latest('id')->first();
        $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/{$what}", $with)->assertOk();
    }

    private function cancel(User $by): void
    {
        Sanctum::actingAs($by);
        $this->postJson('/api/hr/separations/'.EmployeeSeparation::sole()->id.'/cancel', ['reason' => 'عاد عن قراره'])->assertOk();
    }

    /** @param  array<string, list<array{0: string, 1: string}>>  $expected  by the property that holds the person; the rest were told nothing */
    private function assertTold(array $expected): void
    {
        foreach (['hr' => $this->hr, 'gm' => $this->gm, 'head' => $this->head->user, 'employee' => $this->employee->user] as $who => $user) {
            $this->assertSame($expected[$who] ?? [], $this->told($user), $who);
        }
        $this->forget();
    }

    public function test_an_approval_and_a_cancellation(): void
    {
        $this->send();
        $this->assertTold([]);

        $this->decide('approve');
        $record = EmployeeSeparation::sole();
        $row = DB::table('notifications')->where('user_id', $this->hr->id)->sole();
        $this->assertSame(['قرار في إنهاء خدمة', 'employee_separation', $record->id], [$row->title, $row->reference_type, (int) $row->reference_id]);
        $row = DB::table('notifications')->where('user_id', $this->head->user->id)->sole();
        $this->assertSame(['موظف لديك تنتهي خدمته', null], [$row->title, $row->reference_type]);
        $this->assertTold([
            'hr'   => [['separation.decided', "اعتُمد إنهاء خدمة أحمد سعيد. آخر يوم عمل: {$this->day(30)}."]],
            'head' => [['separation.approved', "أحمد سعيد، آخر يوم عمل: {$this->day(30)}."]],
        ]);

        $this->cancel($this->hr);
        $this->assertTold([
            'gm'   => [['separation.cancelled', 'أحمد سعيد يبقى على رأس عمله.']],
            'head' => [['separation.cancelled', 'أحمد سعيد يبقى على رأس عمله.']],
        ]);
    }

    public function test_a_refusal_and_a_request_taken_back(): void
    {
        $this->send();
        $this->decide('reject', ['note' => 'يبقى حتى نهاية المشروع']);
        $this->assertTold(['hr' => [['separation.decided', 'رُفض إنهاء خدمة أحمد سعيد: يبقى حتى نهاية المشروع']]]);
        EmployeeSeparation::query()->delete();

        $this->send();
        $this->cancel($this->hr());
        $this->assertTold([]);
    }

    public function test_a_death(): void
    {
        $this->send(['reason' => 6]);

        $this->assertTold(['head' => [['separation.approved', "أحمد سعيد، آخر يوم عمل: {$this->day(30)}."]]]);
    }

    /** The direct manager is told by nobody else's act but their own. */
    public function test_who_decided_is_not_told_of_it(): void
    {
        $this->unit->update(['manager_id' => null]);   // so المدير العام is the direct manager
        $this->send();
        $this->decide('approve');
        $this->assertTold(['hr' => [['separation.decided', "اعتُمد إنهاء خدمة أحمد سعيد. آخر يوم عمل: {$this->day(30)}."]]]);

        $this->cancel($this->hr);
        $this->assertTold(['gm' => [['separation.cancelled', 'أحمد سعيد يبقى على رأس عمله.']]]);
    }

    public function test_a_closing(): void
    {
        $this->separationOf($this->employee, $this->day(-1));
        $this->undecidedLeave($this->leaver(), $this->employee);
        $this->forget();

        app(SeparationClosing::class)->run(now());

        $this->assertSame('انتهت خدمة موظف', DB::table('notifications')->where('user_id', $this->hr->id)->value('title'));
        $this->assertTold(['hr' => [['separations.attention', "أحمد سعيد، آخر يوم عمل: {$this->day(-1)}. بقي مفتوحاً: 1."]]]);
    }

    public function test_a_unit_changes_hands(): void
    {
        [$unit, , $next] = $this->managerLeaving($this->day(-1));
        [, $second, $unable] = $this->managerLeaving($this->day(-1));
        $this->unit('وحدة أخرى')->update(['manager_id' => $unable->id]);

        app(SeparationClosing::class)->run(now());

        $this->assertSame([['unit.manager_assigned', "وحدة {$unit->name}."]], $this->told($next->user));
        $this->assertNull(DB::table('notifications')->where('user_id', $next->user->id)->value('reference_type'));
        $this->assertSame([], $this->told($unable->user));
        $this->assertSame(
            "{$second->full_name}، آخر يوم عمل: {$this->day(-1)}. بقي مفتوحاً: 0. وحدته بلا مدير: تعذّر تسليمها إلى {$unable->full_name}.",
            $this->told($this->hr)[1][1],
        );
    }

    public function test_the_reason_is_never_sent(): void
    {
        $this->send(['reason' => 7, 'explanation' => 'سرّ أول', 'note' => 'سرّ ثانٍ']);
        $this->decide('approve');
        $this->cancel($this->hr);
        $this->send(['reason' => 4, 'company' => 'سرّ ثالث', 'last_day' => $this->day(-1)]);

        $sent = DB::table('notifications')->get()->map(static fn (object $row): string => $row->title.$row->body)->implode("\n");
        $this->assertNotSame('', $sent);
        foreach (['سرّ', 'أخرى', 'نقل'] as $word) {
            $this->assertStringNotContainsString($word, $sent);
        }
    }

    public function test_the_person_is_told_nothing(): void
    {
        $this->hr(employee: $this->head);   // manages the unit, and holds the permission
        $leaving = ['last_day' => $this->day(1), 'leave_vacant' => true];

        $this->send($leaving, $this->head);
        $this->decide('approve');
        $this->cancel($this->hr);
        $this->send($leaving, $this->head);
        $this->decide('approve');
        $this->at($this->day(2).' 00:00');
        app(SeparationClosing::class)->run(now());

        $this->assertSame(SeparationStatus::Closed, EmployeeSeparation::query()->latest('id')->first()->status);
        $this->assertSame([], $this->told(User::query()->where('employee_id', $this->head->id)->sole()));
    }

    public function test_hr_is_told_in_scope(): void
    {
        $here = $this->hr([], ScopeType::Unit, $this->unit->id);
        $elsewhere = $this->hr([], ScopeType::Unit, $this->leaver()->department_id);
        $this->separationOf($this->employee, $this->day(-1));

        app(SeparationClosing::class)->run(now());

        $this->assertCount(1, $this->told($here));
        $this->assertSame([], $this->told($elsewhere));
    }

    public function test_a_failure_is_told_once(): void
    {
        $this->separationOf($this->employee, $this->day(-1));
        $fails = true;
        EmployeeAssignment::updating(static function () use (&$fails): void {
            $fails && throw new RuntimeException('no');
        });

        app(SeparationClosing::class)->run(now());
        app(SeparationClosing::class)->run(now());

        $this->assertTold(['hr' => [['separations.attention', 'تعذّر إغلاق خدمة أحمد سعيد. تُعاد المحاولة كل ساعة.']]]);

        $fails = false;
        $this->partialMock(NotificationService::class, static fn ($mock) => $mock->shouldReceive('sendToUsers')->andThrow(new RuntimeException('no')));
        $this->assertSame(['closed' => 1, 'failed' => 0], app(SeparationClosing::class)->run(now()));
        $this->assertSame(SeparationStatus::Closed, EmployeeSeparation::sole()->status);
    }
}
