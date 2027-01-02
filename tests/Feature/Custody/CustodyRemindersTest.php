<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Services\CustodyReminders;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Three and seven days after something was handed over and not signed for (custody design §5.2, §11). */
class CustodyRemindersTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    private Employee $holder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at($this->day().' 10:00');
        $this->holder = $this->leaver();
    }

    public function test_three_days_and_seven(): void
    {
        $first = $this->handed($this->holder);
        $this->assertSame([3, 7], $this->toldOn(range(0, 10)));
        $first->delete();

        $second = $this->handed($this->holder);
        $this->assertSame([5, 7], $this->toldOn([0, 1, 2, 5, 6, 7, 8]), 'missed mornings are made up');
        $second->delete();

        $third = $this->handed($this->holder);
        $this->assertSame([8], $this->toldOn([1, 8, 9, 10]), 'one and not two');
        $this->assertNotNull($third->fresh()->reminded_3_at);
        $this->assertNotNull($third->fresh()->reminded_7_at);
    }

    /** Company time: 00:30 there is still the day before in UTC. */
    public function test_the_day_it_was_asked_is_the_companys(): void
    {
        $this->at($this->day(1).' 00:30');
        $this->handed($this->holder);

        $this->assertSame([4], $this->toldOn([3, 4, 5]));
    }

    public function test_one_message_for_all(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->handed($this->holder);
        }
        $alone = $this->leaver();
        $this->handed($alone, item: $this->item(['name' => 'Kia Rio']));

        $this->assertSame(2, app(CustodyReminders::class)->run($this->day(3)));

        $this->assertSame([['custody.reminder', '3 أغراض بانتظار توقيعك.']], $this->custodyTold($this->holder->user));
        $this->assertSame([['custody.reminder', 'Kia Rio.']], $this->custodyTold($alone->user));
        $this->assertDatabaseHas('notifications', ['user_id' => $alone->user->id, 'title' => 'عهدة لم توقّع استلامها', 'reference_type' => 'custody_handover']);
    }

    public function test_who_is_not_reminded(): void
    {
        foreach ([HandoverStatus::Objected, HandoverStatus::Signed, HandoverStatus::Returned, HandoverStatus::Lost, HandoverStatus::Cancelled] as $status) {
            $this->handed($this->holder, ['status' => $status]);
        }
        $away = $this->leaver(['status' => EmployeeStatus::Suspended]);
        $gone = $this->leaver(['status' => EmployeeStatus::Terminated]);
        $waiting = $this->handed($away);
        $this->handed($gone);

        $this->assertSame(0, app(CustodyReminders::class)->run($this->day(3)));
        $this->assertNull($waiting->fresh()->reminded_3_at);

        $away->update(['status' => EmployeeStatus::Active]);
        $this->assertSame(1, app(CustodyReminders::class)->run($this->day(4)));
        $this->assertCount(1, $this->custodyTold($away->user));
    }

    public function test_corrected_starts_again(): void
    {
        $handover = $this->handed($this->holder);
        $this->assertSame([3], $this->toldOn(range(0, 5)));

        $this->at($this->day(5).' 10:00');
        $this->finance();
        $this->patchJson("/api/custody/handovers/{$handover->id}", ['extras' => 'حقيبة'])->assertOk();

        $this->assertSame([8, 12], $this->toldOn(range(6, 14)));
    }

    public function test_a_mark_leaves_no_audit_row(): void
    {
        $handover = $this->handed($this->holder);
        $rows = static fn (): int => DB::table('audit_logs')->where('auditable_type', 'custody_handover')->count();
        $before = $rows();
        $this->at($this->day(3).' 08:00');

        $this->artisan('custody:daily')->assertSuccessful()->expectsOutputToContain('reminded: 1');

        $this->assertSame($before, $rows());
        $this->assertNotNull($handover->fresh()->reminded_3_at);
        $this->assertNull($handover->fresh()->reminded_7_at);
    }

    public function test_it_runs_at_eight(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('custody:daily')->assertSuccessful();
    }

    /**
     * @param  list<int>  $mornings  counted from the day the test began
     * @return list<int> those on which they were told
     */
    private function toldOn(array $mornings): array
    {
        $on = [];
        foreach ($mornings as $morning) {
            $this->forget();
            app(CustodyReminders::class)->run($this->day($morning));
            if ($this->custodyTold($this->holder->user) !== []) {
                $on[] = $morning;
            }
        }

        return $on;
    }
}
