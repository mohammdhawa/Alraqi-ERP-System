<?php

declare(strict_types=1);

namespace Tests\Feature\Leave;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Services\ScheduleAssigner;
use Database\Seeders\SchedulingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Leave\Concerns\LeaveFixtures;
use Tests\TestCase;

/**
 * A leave does not charge an official holiday on a schedule that observes
 * holidays (tasks design §10). 2027-03-27 is a Saturday, 2027-04-01 the
 * holiday (a Thursday), 2027-04-02 a Friday.
 */
class LeaveOnHolidaysTest extends TestCase
{
    use LeaveFixtures;
    use RefreshDatabase;

    private const HOLIDAY = '2027-04-01';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-03-19 10:00:00');
        $this->seed(SchedulingSeeder::class);
        $this->buildLeaveTree();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function holiday(): void
    {
        OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => self::HOLIDAY, 'ends_on' => self::HOLIDAY]);
    }

    private function assign(Employee $employee, string $code, ?string $cycleStart = null): void
    {
        app(ScheduleAssigner::class)->assign($employee, WorkSchedule::where('code', $code)->sole(), '2027-03-20', $cycleStart, User::factory()->create());
    }

    private function file(Employee $employee, string $start, string $end): TestResponse
    {
        $this->actingAsPerson($employee);

        return $this->post('/api/me/leave-requests', [
            'leave_type_id' => $this->type('annual')->id,
            'start_date'    => $start,
            'end_date'      => $end,
        ], ['Accept' => 'application/json']);
    }

    public function test_a_leave_across_a_holiday_charges_one_day_fewer(): void
    {
        $this->holiday();
        $office = $this->people['staff'];
        $this->assign($office, 'OFFICE');

        $this->file($office, '2027-03-27', self::HOLIDAY)->assertCreated()
            ->assertJsonPath('data.leave_request.requested_days', 5);
    }

    public function test_a_guards_leave_still_charges_the_holiday(): void
    {
        $this->holiday();
        $guard = $this->people['staff'];
        $this->assign($guard, 'GUARD', self::HOLIDAY);

        $this->file($guard, self::HOLIDAY, '2027-04-03')->assertCreated()
            ->assertJsonPath('data.leave_request.requested_days', 3);
    }

    public function test_a_leave_filed_before_the_holiday_keeps_its_days(): void
    {
        $office = $this->people['staff'];
        $this->assign($office, 'OFFICE');
        $leaveId = $this->file($office, '2027-03-27', self::HOLIDAY)->assertCreated()
            ->assertJsonPath('data.leave_request.requested_days', 6)
            ->json('data.leave_request.id');

        $this->holiday();

        $this->assertSame(6, (int) LeaveRequest::query()->findOrFail($leaveId)->requested_days);
    }

    public function test_a_leave_wholly_on_holidays_is_refused_as_having_no_working_day(): void
    {
        $this->holiday();
        $office = $this->people['staff'];
        $this->assign($office, 'OFFICE');

        $this->file($office, self::HOLIDAY, '2027-04-02')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'الفترة المحددة لا تتضمن أيام عمل.');
    }
}
