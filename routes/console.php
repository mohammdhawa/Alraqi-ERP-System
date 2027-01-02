<?php

use App\Modules\Attendance\Support\AttendanceCalendar;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Daily cleanup of expired/revoked refresh tokens so the table does not
// grow unbounded. The command keeps revoked tokens for a retention window
// (default 7 days) for forensic analysis before deleting them.
Schedule::command('auth:prune-refresh-tokens')->daily();

// The shift clock (work shifts spec §8): the check-out reminder at each
// duty's end and the close four hours after it, judged in the attendance
// timezone — replacing legacy's one reminder at 17:00 and one close at 23:59
// (decision round S5). Legacy's monthly attendance:cleanup is NOT scheduled:
// records are kept (D7).
$attendance = app(AttendanceCalendar::class);

Schedule::command('attendance:shift-clock')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Selfie files past their retention (three months, Q11); the records stay.
Schedule::command('attendance:purge-selfies')
    ->timezone($attendance->timezone())
    ->dailyAt('03:00');

// The upload import's files and report, an hour after the upload
// (EMPLOYEE_IMPORT_UPLOAD_DESIGN.md §4.6); the runs themselves are kept.
// Every five minutes, so nothing outlives its hour by more than that (U5).
Schedule::command('hr:expire-import-runs')->everyFiveMinutes();

// Recurring tasks' occurrences (tasks design §8): each made ahead of its due
// date, weekly 6 days and monthly 7 (Q5), at 08:00 company time — before the
// reminders below, which therefore see them (owner, Q11).
Schedule::command('tasks:generate-occurrences')
    ->timezone($attendance->timezone())
    ->dailyAt('08:00');

// The tasks' morning (tasks design §11): due-tomorrow reminders and the
// overdue digest to whoever works today, and review passing to a new
// reviewer, at 08:00 company time.
Schedule::command('tasks:daily-reminders')
    ->timezone($attendance->timezone())
    ->dailyAt('08:00');

// The evaluation's morning (evaluation design §11.8): steps nobody holds moved
// on, ended improvement plans closed, entry's reminders, and one digest to
// whoever something waits on, at 08:00 company time.
Schedule::command('performance:daily')
    ->timezone($attendance->timezone())
    ->dailyAt('08:00');

// The employee file's morning (employee file design §7): expiry reminders to
// employees and HR, what waits for HR's review, and the files of papers
// rejected 30 days ago, at 08:00 company time.
Schedule::command('hr:papers-daily')
    ->timezone($attendance->timezone())
    ->dailyAt('08:00');

// Contracts (contracts design §6): HR at 60 and 30 days and once one has
// ended, the direct manager and the employee once at 30 days.
Schedule::command('hr:contracts-daily')
    ->timezone($attendance->timezone())
    ->dailyAt('08:00');

// The end of service (its design §6): every hour, so that a night shift's last
// check-out is waited for and a missed run is made up by the next.
Schedule::command('hr:separations-close')->hourly()->withoutOverlapping(50);

// Its morning (§8): HR 7 days and 1 day before a last day, and once when one
// has passed with no decision, at 08:00 company time.
Schedule::command('hr:separations-daily')
    ->timezone($attendance->timezone())
    ->dailyAt('08:00');

// Custody (its design §5.2): whoever has not signed for what they were handed,
// 3 and 7 days on, at 08:00 company time.
Schedule::command('custody:daily')
    ->timezone($attendance->timezone())
    ->dailyAt('08:00');
