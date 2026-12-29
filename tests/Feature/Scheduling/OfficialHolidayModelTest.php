<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Modules\Auth\Resources\AuditLogDetailResource;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Models\WorkSchedule;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The official holiday calendar (tasks design §10): HR's dated holidays, and
 * each schedule's switch saying whether its people stop on them.
 */
class OfficialHolidayModelTest extends TestCase
{
    use RefreshDatabase;

    private const SWITCH_MIGRATION = 'migrations/Scheduling/2026_12_14_100100_add_observes_holidays_to_work_schedules.php';

    public function test_dates_between_lists_each_covered_day_with_its_name(): void
    {
        OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-02']);
        OfficialHoliday::create(['name' => 'عيد العمال', 'starts_on' => '2027-05-01', 'ends_on' => '2027-05-01']);

        $this->assertSame(
            ['2027-04-01' => 'عيد الفطر', '2027-04-02' => 'عيد الفطر'],
            OfficialHoliday::datesBetween('2027-04-01', '2027-04-30'),
        );
        $this->assertSame(
            ['2027-03-30' => 'عيد الفطر', '2027-03-31' => 'عيد الفطر', '2027-04-01' => 'عيد الفطر', '2027-04-02' => 'عيد الفطر', '2027-05-01' => 'عيد العمال'],
            OfficialHoliday::datesBetween('2027-03-01', '2027-05-31'),
        );
    }

    public function test_a_trashed_holiday_covers_nothing(): void
    {
        OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => '2027-04-01', 'ends_on' => '2027-04-01'])->delete();

        $this->assertSame([], OfficialHoliday::datesBetween('2027-04-01', '2027-04-30'));
    }

    public function test_overlapping_finds_holidays_that_touch_the_range(): void
    {
        OfficialHoliday::create(['name' => 'أ', 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-02']);
        OfficialHoliday::create(['name' => 'ب', 'starts_on' => '2027-04-10', 'ends_on' => '2027-04-10']);

        $this->assertSame(['أ'], OfficialHoliday::overlapping('2027-04-02', '2027-04-09')->pluck('name')->all());
        $this->assertSame([], OfficialHoliday::overlapping('2027-04-03', '2027-04-09')->pluck('name')->all());
    }

    public function test_the_migration_sets_weekly_true_and_cycle_false(): void
    {
        $this->seed(SchedulingSeeder::class);
        DB::table('work_schedules')->update(['observes_holidays' => false]);

        $migration = require database_path(self::SWITCH_MIGRATION);
        $migration->setByKind();

        $this->assertTrue(WorkSchedule::where('code', 'OFFICE')->value('observes_holidays'));
        $this->assertFalse(WorkSchedule::where('code', 'GUARD')->value('observes_holidays'));
    }

    public function test_a_holidays_audit_values_follow_the_audit_read_like_any_public_catalogue(): void
    {
        // Anyone signed in reads the calendar, as leave types and the
        // letterhead: their trail needs only the audit read.
        $this->assertSame(['auth.audit.view'], AuditLogDetailResource::TYPE_VIEW_PERMISSIONS['official_holiday']);
    }
}
