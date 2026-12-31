<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Separations;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Services\SeparationReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** HR's mornings before a last day, and after one nobody decided (end-of-service design §8). */
class SeparationRemindersTest extends TestCase
{
    use RefreshDatabase;
    use SeparationFixtures;

    private User $hr;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at($this->day().' 07:00');
        $this->hr = $this->hr();
        $this->employee = $this->leaver(['first_name' => 'أحمد', 'middle_name' => null, 'last_name' => 'سعيد']);
    }

    /**
     * @param  list<int>  $mornings  counted from the last day
     * @return list<int> those on which HR was told
     */
    private function toldOn(array $mornings, int $lastDay): array
    {
        $on = [];
        foreach ($mornings as $morning) {
            $this->forget();
            app(SeparationReminders::class)->run($this->day($lastDay + $morning));
            if ($this->told($this->hr) !== []) {
                $on[] = $morning;
            }
        }

        return $on;
    }

    private function approved(int $daysAhead): EmployeeSeparation
    {
        EmployeeSeparation::query()->delete();

        return $this->separationOf($this->employee, $this->day($daysAhead), ['approved_at' => now()]);
    }

    public function test_reminders_by_notice(): void
    {
        $all = range(-8, 1);

        $this->approved(30);
        $this->assertSame([-7, -1], $this->toldOn($all, 30));
        $this->approved(5);
        $this->assertSame([-1], $this->toldOn([-5, -4, -3, -2, -1, 0, 1], 5));
        $this->approved(7);   // after that morning's run
        $this->assertSame([-6, -1], $this->toldOn([-6, -5, -4, -3, -2, -1, 0, 1], 7));
        $this->approved(0);
        $this->assertSame([], $this->toldOn([0, 1], 0));
        $this->approved(30);
        $this->assertSame([-5, 0], $this->toldOn([-8, -5, -4, 0, 1], 30), 'missed mornings are made up');
    }

    /** Company time: 00:30 there is still the day before in UTC. */
    public function test_the_day_it_was_approved_is_the_companys(): void
    {
        $this->at($this->day(1).' 00:30');
        $this->approved(7);

        $this->assertSame([-1], $this->toldOn([-6, -5, -1], 7));
    }

    public function test_what_it_says(): void
    {
        $this->approved(7);
        $this->undecidedLeave($this->leaver(), $this->employee);

        app(SeparationReminders::class)->run($this->day());

        $row = DB::table('notifications')->where('user_id', $this->hr->id)->sole();
        $this->assertSame(
            ['separations.attention', 'إنهاء خدمة يحتاج متابعة', "أحمد سعيد، آخر يوم عمل: {$this->day(7)}. ما زال مفتوحاً: 1.", 'employee_separation'],
            [$row->type, $row->title, $row->body, $row->reference_type],
        );
    }

    public function test_no_decision(): void
    {
        $this->separationOf($this->employee, $this->day(), ['status' => SeparationStatus::Pending]);
        $reminders = app(SeparationReminders::class);

        $this->assertSame(['soon' => 0, 'overdue' => 0], $reminders->run($this->day()));
        $this->assertSame(['soon' => 0, 'overdue' => 1], $reminders->run($this->day(1)));
        $this->assertSame(['soon' => 0, 'overdue' => 0], $reminders->run($this->day(2)));

        $this->assertSame([['separations.attention', "مضى آخر يوم عمل لأحمد سعيد ({$this->day()}) دون قرار، وما زال حسابه يعمل."]], $this->told($this->hr));
    }

    public function test_nobody_hears_of_their_own(): void
    {
        $this->separationOf($this->hr->employee, $this->day(7));
        $other = $this->hr();

        app(SeparationReminders::class)->run($this->day());

        $this->assertSame([], $this->told($this->hr));
        $this->assertCount(1, $this->told($other));
    }

    public function test_a_reminder_leaves_no_audit_row(): void
    {
        $record = $this->approved(7);
        $rows = static fn (): int => DB::table('audit_logs')->where('auditable_type', 'employee_separation')->count();
        $before = $rows();

        $this->artisan('hr:separations-daily')->assertSuccessful()->expectsOutputToContain('soon: 1');

        $this->assertSame($before, $rows());
        $this->assertNotNull($record->fresh()->notified_7_at);
        $this->assertNull($record->fresh()->notified_1_at);
    }

    public function test_it_runs_at_eight(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('hr:separations-daily')->assertSuccessful();
    }
}
