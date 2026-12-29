<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Modules\Scheduling\Models\OfficialHoliday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * /api/scheduling/holidays (tasks design §10, §13): anyone signed in reads the
 * calendar; `holidays.manage` writes it.
 */
class OfficialHolidayEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/scheduling/holidays';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function holiday(string $name, string $from, string $to): OfficialHoliday
    {
        return OfficialHoliday::create(['name' => $name, 'starts_on' => $from, 'ends_on' => $to]);
    }

    public function test_anyone_signed_in_lists_the_years_holidays(): void
    {
        $this->holiday('رأس السنة', '2026-12-31', '2027-01-01');
        $this->holiday('عيد الفطر', '2027-03-30', '2027-04-02');
        $this->holiday('عيد الميلاد', '2027-12-25', '2027-12-25');
        $this->holiday('العام القادم', '2028-01-01', '2028-01-01');

        $this->actingAsUserWithPermissions([]);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.name', 'رأس السنة')
            ->assertJsonPath('data.1.name', 'عيد الفطر')
            ->assertJsonPath('data.1.starts_on', '2027-03-30')
            ->assertJsonPath('data.1.ends_on', '2027-04-02')
            ->assertJsonPath('data.1.days', 4);
    }

    public function test_listing_needs_a_sign_in(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_listing_a_range_returns_overlapping_holidays_only(): void
    {
        $this->holiday('عيد الفطر', '2027-03-30', '2027-04-02');
        $this->holiday('عيد العمال', '2027-05-01', '2027-05-01');

        $this->actingAsUserWithPermissions([]);

        $this->getJson(self::URL.'?from=2027-04-01&to=2027-04-30')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'عيد الفطر');
    }

    public function test_hr_adds_a_holiday(): void
    {
        $user = $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->postJson(self::URL, ['name' => '  عيد الفطر ', 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-02'])
            ->assertCreated()
            ->assertJsonPath('message', 'تمت إضافة العطلة.')
            ->assertJsonPath('data.name', 'عيد الفطر')
            ->assertJsonPath('data.days', 4);

        $this->assertSame($user->id, OfficialHoliday::sole()->created_by);
    }

    public function test_without_the_permission_writes_are_refused(): void
    {
        $holiday = $this->holiday('عيد الفطر', '2027-04-01', '2027-04-01');
        $this->actingAsUserWithPermissions(['scheduling.manage']);

        $this->postJson(self::URL, ['name' => 'عيد', 'starts_on' => '2027-05-01', 'ends_on' => '2027-05-01'])->assertForbidden();
        $this->patchJson(self::URL."/{$holiday->id}", ['name' => 'عيد'])->assertForbidden();
        $this->deleteJson(self::URL."/{$holiday->id}")->assertForbidden();
    }

    public function test_ends_before_starts_is_refused(): void
    {
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->postJson(self::URL, ['name' => 'عيد', 'starts_on' => '2027-04-02', 'ends_on' => '2027-04-01'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ends_on.0', 'لا يمكن أن تنتهي العطلة قبل أن تبدأ.');
    }

    public function test_more_than_31_days_is_refused(): void
    {
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->postJson(self::URL, ['name' => 'طويلة', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-01'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ends_on.0', 'لا تتجاوز العطلة الواحدة 31 يوماً.');
        $this->postJson(self::URL, ['name' => 'طويلة', 'starts_on' => '2027-07-01', 'ends_on' => '2027-07-31'])
            ->assertCreated()
            ->assertJsonPath('data.days', 31);
    }

    public function test_an_overlap_is_refused_with_the_other_name(): void
    {
        $this->holiday('عيد الفطر', '2027-03-30', '2027-04-02');
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->postJson(self::URL, ['name' => 'أخرى', 'starts_on' => '2027-04-02', 'ends_on' => '2027-04-03'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.starts_on.0', 'تتداخل هذه العطلة مع عطلة «عيد الفطر».');
        $this->postJson(self::URL, ['name' => 'أخرى', 'starts_on' => '2027-04-03', 'ends_on' => '2027-04-03'])
            ->assertCreated();
    }

    public function test_a_trashed_holiday_does_not_conflict(): void
    {
        $this->holiday('ملغاة', '2027-04-01', '2027-04-01')->delete();
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->postJson(self::URL, ['name' => 'عيد', 'starts_on' => '2027-04-01', 'ends_on' => '2027-04-01'])->assertCreated();
    }

    public function test_updating_a_holiday_does_not_conflict_with_itself(): void
    {
        $holiday = $this->holiday('عيد الفطر', '2027-03-30', '2027-04-02');
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->patchJson(self::URL."/{$holiday->id}", ['name' => 'عيد الفطر المبارك', 'ends_on' => '2027-04-03'])
            ->assertOk()
            ->assertJsonPath('message', 'تم تعديل العطلة.')
            ->assertJsonPath('data.name', 'عيد الفطر المبارك')
            ->assertJsonPath('data.days', 5);
    }

    public function test_an_update_is_checked_against_its_own_other_end(): void
    {
        $holiday = $this->holiday('عيد الفطر', '2027-03-30', '2027-04-02');
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->patchJson(self::URL."/{$holiday->id}", ['ends_on' => '2027-03-29'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.ends_on.0', 'لا يمكن أن تنتهي العطلة قبل أن تبدأ.');
    }

    public function test_a_past_holiday_can_be_added(): void
    {
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->postJson(self::URL, ['name' => 'رأس السنة', 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-01'])->assertCreated();
    }

    public function test_delete_soft_deletes(): void
    {
        $holiday = $this->holiday('عيد الفطر', '2027-04-01', '2027-04-01');
        $this->actingAsUserWithPermissions(['holidays.manage']);

        $this->deleteJson(self::URL."/{$holiday->id}")->assertOk()->assertJsonPath('message', 'تم حذف العطلة.');

        $this->assertSoftDeleted($holiday);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data');
    }
}
