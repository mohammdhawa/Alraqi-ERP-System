<?php

declare(strict_types=1);

namespace Tests\Feature\Attendance;

use App\Modules\Attendance\Enums\AttendanceEventType;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Work shifts, step 1 (plan Task 1): every record carries the date of the
 * shift it belongs to. Until schedules exist that is the date it was
 * recorded on, in the attendance timezone — exactly today's grouping.
 */
class ShiftDateColumnTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/Attendance/2026_11_10_100000_add_shift_columns_to_attendance_records.php';

    private const INDEX_MIGRATION = 'migrations/Attendance/2026_12_10_100000_index_attendance_records_by_shift_date.php';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_backfill_matches_the_recorded_date_on_every_row(): void
    {
        // Newest first, as a rollback goes: the index stands on the column.
        $index = require database_path(self::INDEX_MIGRATION);
        $index->down();
        $migration = require database_path(self::MIGRATION);
        $migration->down();

        $employee = Employee::factory()->create();
        foreach (['2026-06-21 08:00:00', '2026-06-21 23:59:00'] as $at) {
            DB::table('attendance_records')->insert([
                'employee_id' => $employee->id, 'type' => AttendanceEventType::CheckIn->value, 'source' => 1,
                'recorded_at' => $at, 'latitude' => 33.5, 'longitude' => 36.3,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration->up();
        $index->up();

        $this->assertSame(['2026-06-21', '2026-06-21'], AttendanceRecord::query()->orderBy('id')->get()
            ->map(fn (AttendanceRecord $r): string => $r->shift_date->toDateString())->all());
        $this->assertSame(0, AttendanceRecord::query()->whereRaw('shift_date <> DATE(recorded_at)')->count());
    }

    public function test_a_record_created_without_a_shift_date_takes_its_recorded_date(): void
    {
        $record = AttendanceRecord::factory()->checkIn()->create(['recorded_at' => '2026-06-21 08:00:00']);

        $this->assertSame('2026-06-21', $record->fresh()->shift_date->toDateString());
        $this->assertFalse($record->fresh()->outside_schedule);
        $this->assertNull($record->fresh()->checkout_reminded_at);
    }

    public function test_a_check_in_sent_in_utc_near_midnight_is_dated_locally(): void
    {
        Storage::fake('local');
        Carbon::setTestNow('2026-11-15 00:40:00');
        $employee = Employee::factory()->create();
        Sanctum::actingAs(User::factory()->create(['employee_id' => $employee->id, 'must_change_password' => false]));

        $this->postJson('/api/me/attendance', [
            'type'        => AttendanceEventType::CheckIn->value,
            'latitude'    => 33.5,
            'longitude'   => 36.3,
            'selfie'      => UploadedFile::fake()->create('selfie.jpg', 100, 'image/jpeg'),
            'recorded_at' => '2026-11-14T21:30:00Z',
        ])->assertCreated();

        $this->assertSame('2026-11-15', AttendanceRecord::query()->sole()->shift_date->toDateString());
    }

    public function test_on_date_filters_by_shift_date(): void
    {
        $record = AttendanceRecord::factory()->checkIn()->create([
            'recorded_at' => '2026-06-22 06:00:00', 'shift_date' => '2026-06-21',
        ]);

        $this->assertSame([$record->id], AttendanceRecord::query()->onDate('2026-06-21')->pluck('id')->all());
        $this->assertSame([], AttendanceRecord::query()->onDate('2026-06-22')->pluck('id')->all());
        $this->assertSame([$record->id], AttendanceRecord::query()->inDateRange('2026-06-21', '2026-06-21')->pluck('id')->all());
    }

    /** Both ends count, and neither neighbour — the last day is the one a string comparison loses on SQLite. */
    public function test_a_range_holds_both_its_ends_and_no_more(): void
    {
        $ids = [];
        foreach (['2026-06-20', '2026-06-21', '2026-06-22', '2026-06-23'] as $date) {
            $ids[$date] = AttendanceRecord::factory()->checkIn()->create(['recorded_at' => "{$date} 08:00:00", 'shift_date' => $date])->id;
        }
        $in = fn (?string $from, ?string $to): array => AttendanceRecord::query()->inDateRange($from, $to)->orderBy('id')->pluck('id')->all();

        $this->assertSame([$ids['2026-06-21'], $ids['2026-06-22']], $in('2026-06-21', '2026-06-22'));
        $this->assertSame([$ids['2026-06-22'], $ids['2026-06-23']], $in('2026-06-22', null));
        $this->assertSame([$ids['2026-06-20'], $ids['2026-06-21']], $in(null, '2026-06-21'));
        $this->assertCount(4, $in(null, null));
    }

    public function test_a_month_and_a_year_hold_their_first_and_last_moments(): void
    {
        $ids = [];
        foreach (['2025-12-31 23:59:59', '2026-01-01 00:00:00', '2026-11-30 23:59:59', '2026-12-01 00:00:00', '2026-12-31 23:59:59', '2027-01-01 00:00:00'] as $at) {
            $ids[$at] = AttendanceRecord::factory()->checkIn()->create(['recorded_at' => $at])->id;
        }
        $of = fn (string ...$at): array => array_map(fn (string $a): int => $ids[$a], $at);

        $this->assertSame($of('2026-12-01 00:00:00', '2026-12-31 23:59:59'), AttendanceRecord::query()->inMonth(12, 2026)->orderBy('id')->pluck('id')->all());
        $this->assertSame(
            $of('2026-01-01 00:00:00', '2026-11-30 23:59:59', '2026-12-01 00:00:00', '2026-12-31 23:59:59'),
            AttendanceRecord::query()->inYear(2026)->orderBy('id')->pluck('id')->all(),
        );
    }

    /** A date wrapped in a function would scan the whole table, which only grows. */
    public function test_a_date_across_everyone_is_read_through_the_index(): void
    {
        $query = AttendanceRecord::query()->onDate('2026-06-21');
        $plan = collect(DB::select('explain query plan '.$query->toSql(), $query->getBindings()))->pluck('detail')->implode(' ');

        $this->assertStringContainsString('attendance_records_shift_date_index', $plan);
    }
}
