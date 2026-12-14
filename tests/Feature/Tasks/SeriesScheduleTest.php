<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Enums\TaskFrequency;
use App\Modules\Tasks\Models\TaskSeries;
use App\Modules\Tasks\Support\SeriesSchedule;
use Tests\TestCase;

/**
 * Which due dates a series has (tasks design §8; plan E10).
 */
class SeriesScheduleTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function series(array $attributes): TaskSeries
    {
        return new TaskSeries($attributes + ['starts_on' => '2027-01-01']);
    }

    public function test_weekly_dates_fall_on_the_weekday_within_start_and_end(): void
    {
        $series = $this->series(['frequency' => TaskFrequency::Weekly, 'weekday' => 4, 'starts_on' => '2027-03-15', 'ends_on' => '2027-04-01']);

        $this->assertSame(['2027-03-18', '2027-03-25', '2027-04-01'], (new SeriesSchedule)->dueDates($series, '2027-03-01', '2027-04-30'));
    }

    public function test_a_monthly_day_past_the_months_end_is_its_last_day(): void
    {
        $series = $this->series(['frequency' => TaskFrequency::Monthly, 'day_of_month' => 31]);
        $schedule = new SeriesSchedule;

        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], $schedule->dueDates($series, '2027-01-01', '2027-04-30'));
        $this->assertSame(['2028-02-29'], $schedule->dueDates($series, '2028-02-01', '2028-02-29'));
    }

    public function test_a_monthly_window_starting_mid_month_keeps_only_dates_inside(): void
    {
        $series = $this->series(['frequency' => TaskFrequency::Monthly, 'day_of_month' => 10]);

        $this->assertSame(['2027-04-10'], (new SeriesSchedule)->dueDates($series, '2027-03-15', '2027-04-14'));
    }

    public function test_the_lead_is_six_days_weekly_and_seven_monthly(): void
    {
        $schedule = new SeriesSchedule;

        $this->assertSame(6, $schedule->leadDays(TaskFrequency::Weekly));
        $this->assertSame(7, $schedule->leadDays(TaskFrequency::Monthly));
    }

    public function test_next_due_follows_the_last_generated_and_ends(): void
    {
        $schedule = new SeriesSchedule;
        $weekly = ['frequency' => TaskFrequency::Weekly, 'weekday' => 4, 'starts_on' => '2027-03-15'];

        $this->assertSame('2027-03-18', $schedule->nextDue($this->series($weekly)));
        $this->assertSame('2027-03-25', $schedule->nextDue($this->series($weekly + ['last_generated_due' => '2027-03-18'])));
        $this->assertNull($schedule->nextDue($this->series($weekly + ['last_generated_due' => '2027-03-18', 'ends_on' => '2027-03-20'])));
        $this->assertNull($schedule->nextDue($this->series($weekly + ['stopped_at' => '2027-03-16 10:00:00'])));
    }

    public function test_after_a_change_the_next_date_is_in_a_later_week_or_month(): void
    {
        $schedule = new SeriesSchedule;
        $last = ['starts_on' => '2027-03-15', 'last_generated_due' => '2027-03-18'];

        // Thursday 03-18 made; moved to Friday: not 03-19, the same Saturday–Friday week.
        $this->assertSame('2027-03-26', $schedule->nextDue($this->series(['frequency' => TaskFrequency::Weekly, 'weekday' => 5] + $last)));
        // Moved to Saturday: 03-20 starts the next week.
        $this->assertSame('2027-03-20', $schedule->nextDue($this->series(['frequency' => TaskFrequency::Weekly, 'weekday' => 6] + $last)));
        // Weekly to monthly on the 20th: not 03-20, March already had one.
        $this->assertSame('2027-04-20', $schedule->nextDue($this->series(['frequency' => TaskFrequency::Monthly, 'day_of_month' => 20] + $last)));
        // Monthly on the 20th moved to the 31st: April, not 03-31.
        $this->assertSame('2027-04-30', $schedule->nextDue($this->series(['frequency' => TaskFrequency::Monthly, 'day_of_month' => 31, 'starts_on' => '2027-03-01', 'last_generated_due' => '2027-03-20'])));
    }
}
