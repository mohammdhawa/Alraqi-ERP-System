<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Contracts;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Services\ContractReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** The contracts' morning, and the renewal's message (contracts design §6). */
class ContractRemindersTest extends TestCase
{
    use ContractFixtures;
    use RefreshDatabase;

    private Employee $head;

    private User $manager;

    private Employee $employee;

    private User $account;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        [, $this->head, $this->manager, $this->employee] = $this->managed();
        $this->employee->update(['first_name' => 'أحمد', 'middle_name' => null, 'last_name' => 'سعيد']);
        $this->account = $this->accountOf($this->employee);
        $this->hr = $this->contractsUser();
    }

    /** @return array{employees: int, managers: int, hr: int} the morning this many days from today */
    private function morning(int $day = 0): array
    {
        return app(ContractReminders::class)->run($this->day($day));
    }

    private function ending(int $days, ?Employee $employee = null): EmployeeContract
    {
        return $this->contractOf($employee ?? $this->employee, $this->day($days - 200), $this->day($days));
    }

    /** @return list<array{0: string, 1: string}> type and body, in order */
    private function told(User $user): array
    {
        return DB::table('notifications')->where('user_id', $user->id)->orderBy('id')->get()
            ->map(static fn (object $row): array => [$row->type, $row->body])->all();
    }

    public function test_each_reminder_goes_once(): void
    {
        $this->ending(0);

        $sent = array_map(fn (int $day): array => array_values($this->morning($day)), [-61, -60, -59, -30, -29, 0, 1, 2]);

        $this->assertSame([[0, 0, 0], [0, 0, 1], [0, 0, 0], [1, 1, 1], [0, 0, 0], [0, 0, 0], [0, 0, 1], [0, 0, 0]], $sent);
        $this->assertSame([['contract.expiring', "ينتهي عقدك في {$this->day()}."]], $this->told($this->account));
        $this->assertSame([['contract.opinion_wanted', "ينتهي عقد أحمد سعيد في {$this->day()}."]], $this->told($this->manager));
        $this->assertSame([
            ['contracts.expiring', 'تنتهي خلال 60 يوماً: 1. انتهت دون تجديد: 0.'],
            ['contracts.expiring', 'تنتهي خلال 60 يوماً: 1. انتهت دون تجديد: 0.'],
            ['contracts.expiring', 'تنتهي خلال 60 يوماً: 0. انتهت دون تجديد: 1.'],
        ], $this->told($this->hr));
    }

    public function test_a_missed_morning_is_made_up(): void
    {
        $this->ending(0);

        $this->assertSame([1, 1, 1], array_values($this->morning(-20)));
        $this->assertSame([0, 0, 0], array_values($this->morning(-19)));
    }

    /** HR types in what the drawers hold: those that ended long ago remind nobody but HR, once. */
    public function test_a_backlog_is_one_message(): void
    {
        foreach (range(1, 5) as $n) {
            $employee = $this->contracted(['department_id' => $this->employee->department_id]);
            $this->accountOf($employee);
            $this->ending(-30 * $n, $employee);
        }

        $this->assertSame([0, 0, 1], array_values($this->morning()));
        $this->assertSame([['contracts.expiring', 'تنتهي خلال 60 يوماً: 0. انتهت دون تجديد: 5.']], $this->told($this->hr));
        $this->assertSame([0, 0, 0], array_values($this->morning(1)));
        $this->assertSame(1, DB::table('notifications')->count());
    }

    /** These go once only, so one that fails must not take the morning with it. */
    public function test_a_failure_loses_one_message(): void
    {
        $this->ending(5);
        $second = $this->contracted(['department_id' => $this->employee->department_id]);
        $account = $this->accountOf($second);
        $this->ending(6, $second);

        $real = app(NotificationService::class);
        $calls = 0;
        $this->partialMock(NotificationService::class, static fn ($mock) => $mock->shouldReceive('sendToUsers')
            ->andReturnUsing(static function (...$sent) use ($real, &$calls) {
                return ++$calls === 1 ? throw new RuntimeException('hiccup') : $real->sendToUsers(...$sent);
            }));

        $this->morning();

        $this->assertSame([], $this->told($this->account));
        $this->assertCount(1, $this->told($account));
        $this->assertCount(2, $this->told($this->manager));
        $this->assertCount(1, $this->told($this->hr));
        $this->assertSame([0, 0, 0], array_values($this->morning(1)));
    }

    /** A morning that stops half way leaves what it did not reach to the next. */
    public function test_a_contract_is_marked_when_its_turn_comes(): void
    {
        $first = $this->ending(5);
        $second = $this->ending(6, $this->contracted(['department_id' => $this->employee->department_id]));
        $seen = null;
        $this->partialMock(NotificationService::class, static function ($mock) use (&$seen, $second): void {
            $mock->shouldReceive('sendToUsers')->andReturnUsing(static function () use (&$seen, $second): int {
                $seen ??= [$second->fresh()->notified_30_at, $second->fresh()->hr_60_notified_at];

                return 1;
            });
        });

        $this->morning();

        $this->assertSame([null, null], $seen);
        $this->assertNotNull($first->fresh()->notified_30_at);
        $this->assertNotNull($second->fresh()->hr_60_notified_at);
    }

    public function test_a_renewal_stops_them(): void
    {
        $this->ending(0);
        $this->morning(-60);
        $renewal = $this->contractOf($this->employee, $this->day(), $this->day(300));

        foreach ([-30, 0, 1] as $day) {
            $this->assertSame([0, 0, 0], array_values($this->morning($day)));
        }

        $renewal->delete();   // recorded by mistake: the one before counts again
        $this->assertSame([0, 0, 1], array_values($this->morning(1)));
    }

    public function test_a_new_last_day_starts_again(): void
    {
        $contract = $this->ending(0);
        $this->morning(-10);
        $this->patchJson("/api/hr/employees/{$this->employee->id}/contracts/{$contract->id}", ['ends_on' => $this->day(10)])->assertOk();

        $this->assertSame([1, 1, 1], array_values($this->morning()));
    }

    public function test_who_is_not_reminded(): void
    {
        $this->ending(5, $this->contracted(['status' => EmployeeStatus::Terminated]));
        $this->ending(5, $this->contracted())->delete();
        $this->contractOf($this->contracted(['employment_type' => EmploymentType::Tenured]), $this->day(-300), null);
        $this->contractOf($this->contracted(), $this->day(2), $this->day(25));   // not started

        $this->assertSame([0, 0, 0], array_values($this->morning()));

        $this->employee->update(['status' => EmployeeStatus::Suspended]);
        $this->ending(5);
        $this->assertSame([1, 1, 1], array_values($this->morning()));
        $this->assertSame([['contracts.expiring', 'تنتهي خلال 60 يوماً: 1. انتهت دون تجديد: 0.']], $this->told($this->hr));
    }

    public function test_hr_counts_its_own_scope(): void
    {
        $scoped = $this->contractsUser([], ScopeType::Unit, $this->employee->department_id);
        $administrator = $this->actingAsAdmin();
        $administrator->update(['employee_id' => $this->needless()->id]);
        $this->ending(5, $this->contracted());

        $this->assertSame(1, $this->morning()['hr']);
        $this->assertSame([], $this->told($scoped));

        $this->ending(5);
        $this->assertSame(2, $this->morning()['hr']);
        $this->assertSame([['contracts.expiring', 'تنتهي خلال 60 يوماً: 1. انتهت دون تجديد: 0.']], $this->told($scoped));
        $this->assertSame([], $this->told($administrator));
    }

    public function test_no_manager_above(): void
    {
        $this->ending(5, $this->contracted(['department_id' => null]));

        $this->assertSame([1, 0, 1], array_values($this->morning()));
    }

    public function test_the_renewal_is_told_only_to_who_was_warned(): void
    {
        $url = "/api/hr/employees/{$this->employee->id}/contracts";
        $renewal = ['kind' => 1, 'starts_on' => $this->day(5), 'ends_on' => $this->day(95)];
        $first = $this->ending(5);

        // Before the warning: nothing.
        $id = $this->postJson($url, $renewal)->assertCreated()->json('data.id');
        $this->assertSame([], $this->told($this->account));
        $this->deleteJson("{$url}/{$id}", ['reason' => 'أُدخل بالخطأ'])->assertOk();

        $this->morning();
        $this->postJson($url, ['kind' => 1, 'starts_on' => $this->day(-900), 'ends_on' => $this->day(-800)])->assertCreated();   // an older one
        $this->assertSame(['contract.expiring'], array_column($this->told($this->account), 0));

        $this->postJson($url, $renewal)->assertCreated();
        $this->assertSame(['contract.renewed', "يبدأ عقدك الجديد في {$this->day(5)}."], $this->told($this->account)[1]);

        $this->postJson($url, ['kind' => 1, 'starts_on' => $this->day(95), 'ends_on' => $this->day(180)])->assertCreated();
        $this->assertCount(2, $this->told($this->account));
        $this->assertNotNull($first->fresh()->notified_30_at);
    }

    /** Marked and told outside the trail, and marked first: a failure never repeats it every morning. */
    public function test_the_reminder_leaves_no_audit_row(): void
    {
        $contract = $this->ending(5);
        $before = DB::table('audit_logs')->where('auditable_type', 'employee_contract')->count();

        $this->artisan('hr:contracts-daily')->assertSuccessful()->expectsOutputToContain('employees: 1');

        $this->assertSame($before, DB::table('audit_logs')->where('auditable_type', 'employee_contract')->count());
        $this->assertNotNull($contract->fresh()->notified_30_at);
        $this->assertNotNull($contract->fresh()->hr_60_notified_at);
        $this->assertNull($contract->fresh()->ended_notified_at);
    }

    public function test_the_subject_opens_the_contract(): void
    {
        $contract = $this->ending(5);
        $this->morning();

        $rows = DB::table('notifications')->whereIn('user_id', [$this->account->id, $this->manager->id])->get();
        foreach ($rows as $row) {
            $this->assertSame(['employee_contract', $contract->id], [$row->reference_type, (int) $row->reference_id]);
        }
        $this->assertCount(2, $rows);
    }
}
