# Tasks piece 1 — the official holiday calendar: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR keeps a calendar of official holidays; on a holiday, a person whose work schedule observes holidays has no expected shift — so attendance shows the day as a named holiday, not an absence, and leave does not charge it — while the guards' cycle keeps working.

**Architecture:** An `official_holidays` table in the Scheduling module, and `work_schedules.observes_holidays`. The holiday is applied **inside `ScheduleResolver::resolve()`**, after HR's one-off change and before the assignment or default schedule: an observing schedule yields no shift on a holiday, source `holiday`. Every reader of `ExpectedShifts` (reports, the shift clock, leave charging, `/api/me`, the check-in rules) therefore sees the holiday with no change of its own. One new contract method, `holidaysFor()`, gives the holiday's name to the reports and later to tasks. The dashboard gains a holidays screen, a switch on the schedule form, and the name on the calendar and the attendance grid.

**Tech Stack:** Laravel 12, PHPUnit, Pint (backend); React 18, react-bootstrap, `node --test` (dashboard `../erp-dashboard`).

**Spec:** [`docs/superpowers/specs/2026-12-13-tasks-design.md`](../specs/2026-12-13-tasks-design.md) §10, §14 piece 1, §15 Q1 — "spec §n" below. Decision: [`DECISION_ROUND_PERFORMANCE.md`](../../DECISION_ROUND_PERFORMANCE.md) P4.

## Global Constraints

- **Branch** `holiday-calendar` from `main` in both repositories.
- **No commit, stage, reset, stash or push without the owner's explicit go-ahead.** Leave changes in the working tree; `git add -N` new files. Each task ends with **Stop** instead of a commit.
- Another agent may edit these trees: `git status` and re-read a file before editing it.
- **Where it lives:** the Scheduling module; routes under **`/api/scheduling/holidays`** (the module's prefix — spec §13's `/api/holidays` was an outline).
- **Permission:** `holidays.manage`, label «إدارة العطل الرسمية», in the `scheduling` group of `PermissionSeeder`, seeded into no role. Reading the list needs only `auth:sanctum`.
- **Table** `official_holidays`: `id`, `name` string(100), `starts_on` date, `ends_on` date, `created_by` FK users null `nullOnDelete`, timestamps, soft deletes; index `(starts_on, ends_on)`.
- **Rules:** `ends_on` ≥ `starts_on`; at most **31** days inclusive; **no overlap** with another live (not trashed) holiday — the row being updated excluded. Past dates are allowed (HR may record a holiday late).
- **`work_schedules.observes_holidays`** bool: the data migration sets **true for every `Weekly` schedule, false for every `Cycle`** (`OFFICE` true, `GUARD` false today). A new schedule takes the same default by its kind unless the request sends the field. Editable on update, including on the default schedule.
- **Precedence on a date** (spec §10): HR's one-off change (`shift_changes`, incl. a swap) → **holiday, if the schedule in force observes it** → assignment / default schedule. A holiday never removes a changed day.
- **Nothing stored is re-derived:** reports derive when read (a holiday added later relabels past days); a check-in already recorded keeps its `shift_date` and `outside_schedule` (no rematch); leave already filed keeps `requested_days`.
- **Arabic copy, exact:** «تمت إضافة العطلة.» · «تم تعديل العطلة.» · «تم حذف العطلة.» · «لا يمكن أن تنتهي العطلة قبل أن تبدأ.» · «لا تتجاوز العطلة الواحدة 31 يوماً.» · «تتداخل هذه العطلة مع عطلة «{name}».» · attributes «اسم العطلة» «تاريخ البدء» «تاريخ الانتهاء» · schedule switch «تُطبَّق عليه العطل الرسمية» · dashboard day label «عطلة رسمية: {name}» · menu «العطل الرسمية».
- **Gates** — backend: `php artisan test`, `vendor/bin/pint --test`; dashboard: `npm test`, `VITE_API_URL=https://example.test npm run build`, `npx eslint <touched js/jsx> --rule "react/prop-types: off"`.

## Review Focus

- **Someone called in on a holiday.** HR records a one-off shift for an office employee on a holiday: they are expected, reminded and can be absent. Test in Task 3 (`test_a_change_on_a_holiday_wins`).
- **A holiday recorded after people worked it.** A check-in already on that day shows as present (the record decides the state), never absent, and is not rematched. Test in Task 4 (`test_a_holiday_added_later_keeps_a_recorded_day_present`).
- **Leave around a new holiday.** A request filed before the holiday keeps its days; the same request filed after charges one day fewer. Test in Task 4.
- **The guards keep working.** On a holiday a `GUARD` employee is still expected, reminded and closed by the shift clock. Tests in Tasks 3 and 4.
- **Ranges that cut a holiday.** A holiday 2027-03-30 → 2027-04-02 read for April only covers 04-01 and 04-02; an update that does not move a holiday never conflicts with itself. Tests in Tasks 2 and 3.

---

### Task 1 (backend): the table, the model, the schedule's switch

**Files:**
- Create: `database/migrations/Scheduling/2026_12_14_100000_create_official_holidays_table.php`
- Create: `database/migrations/Scheduling/2026_12_14_100100_add_observes_holidays_to_work_schedules.php` (column + data by kind)
- Create: `app/Modules/Scheduling/Models/OfficialHoliday.php`
- Modify: `app/Modules/Scheduling/Models/WorkSchedule.php` (fillable, cast, creating default)
- Modify: `app/Modules/Scheduling/Requests/WorkScheduleRequest.php`, `app/Modules/Scheduling/Resources/WorkScheduleResource.php`
- Modify: `database/seeders/SchedulingSeeder.php` (nothing to pass: the creating default covers it — verify)
- Test: `tests/Feature/Scheduling/OfficialHolidayModelTest.php`, extend `tests/Feature/Scheduling/ScheduleModelTest.php`

**Interfaces:**
- Produces: `OfficialHoliday` (`$fillable` name, starts_on, ends_on, created_by; casts dates); `static OfficialHoliday::datesBetween(string $from, string $to): array<string, string>` — every date in `[from, to]` covered by a live holiday → its name, clipped to the range; `scopeOverlapping(Builder, string $from, string $to)`.
- Produces: `WorkSchedule::$observes_holidays` (bool); on `creating`, when not set, `true` for `Weekly`, `false` for `Cycle`. Resource key `observes_holidays`; request rule `'observes_holidays' => ['sometimes', 'boolean']`, attribute «تطبيق العطل الرسمية».

- [ ] **Step 1: Write the failing tests** — `test_dates_between_lists_each_covered_day_with_its_name` (holiday «عيد الفطر» 2027-03-30→2027-04-02; `datesBetween('2027-04-01','2027-04-30')` === `['2027-04-01'=>'عيد الفطر','2027-04-02'=>'عيد الفطر']`); `test_a_trashed_holiday_covers_nothing`; `test_the_migration_sets_weekly_true_and_cycle_false` (after `migrate`, `OFFICE` true, `GUARD` false — follow `DefaultScheduleMigrationTest`); `test_a_new_schedule_defaults_by_kind` and `test_an_explicit_value_wins` (in `ScheduleModelTest`); the schedule resource carries `observes_holidays`.
- [ ] **Step 2: Run** `php artisan test --filter="OfficialHolidayModelTest|ScheduleModelTest"` → FAIL.
- [ ] **Step 3: Implement** the two migrations, the model, the `WorkSchedule` changes, the request rule and resource key.
- [ ] **Step 4: Run** the filter → PASS; then `php artisan test --filter=Scheduling` → green.
- [ ] **Step 5: Stop** — changes unstaged for review.

---

### Task 2 (backend): the holidays endpoints and the permission

**Files:**
- Create: `app/Modules/Scheduling/Controllers/OfficialHolidayController.php`
- Create: `app/Modules/Scheduling/Requests/OfficialHolidayRequest.php`, `app/Modules/Scheduling/Requests/OfficialHolidaysIndexRequest.php`
- Create: `app/Modules/Scheduling/Resources/OfficialHolidayResource.php`
- Modify: `app/Modules/Scheduling/routes.php`, `database/seeders/PermissionSeeder.php`
- Modify: `docs/API_DOCUMENTATION.md` (a new subsection beside the scheduling ones)
- Test: `tests/Feature/Scheduling/OfficialHolidayEndpointsTest.php`

**Interfaces:**
- Consumes: Task 1's `OfficialHoliday`, `scopeOverlapping`.
- Produces: `GET /api/scheduling/holidays?from=&to=` (any authenticated user; default the current calendar year in the company timezone; holidays overlapping the range, by `starts_on`; paginated per `API_BUILD_STANDARD.md`, `per_page` ≤ 100) · `POST` · `PATCH /{holiday}` · `DELETE /{holiday}` (soft) — the three writes behind `permission:holidays.manage`, `audit` middleware. Resource: `id, name, starts_on, ends_on, days` (inclusive count), `created_at`.

- [ ] **Step 1: Write the failing tests** — `test_anyone_signed_in_lists_the_years_holidays`; `test_listing_a_range_returns_overlapping_holidays_only`; `test_hr_adds_a_holiday` (201, message «تمت إضافة العطلة.», `created_by` set); `test_without_the_permission_writes_are_refused` (403); `test_ends_before_starts_is_refused` (422, «لا يمكن أن تنتهي العطلة قبل أن تبدأ.»); `test_more_than_31_days_is_refused` (32 days → 422, «لا تتجاوز العطلة الواحدة 31 يوماً.»; 31 → 201); `test_an_overlap_is_refused_with_the_other_name` (422, «تتداخل هذه العطلة مع عطلة «عيد الفطر».»); `test_updating_a_holiday_does_not_conflict_with_itself`; `test_a_past_holiday_can_be_added`; `test_delete_soft_deletes` («تم حذف العطلة.», gone from the list).
- [ ] **Step 2: Run** `php artisan test --filter=OfficialHolidayEndpointsTest` → FAIL.
- [ ] **Step 3: Implement** routes, request (the three rules of Global Constraints in `after()`), controller, resource; add `holidays.manage` and its label to `PermissionSeeder`.
- [ ] **Step 4: Run** the filter → PASS; then `php artisan test` — update the exact permission-count assertions that now fail by one (and nothing else), and `PermissionSeeder`'s doc count.
- [ ] **Step 5: Document** the four endpoints in `API_DOCUMENTATION.md`, in the style of the scheduling sections.
- [ ] **Step 6: Stop.**

---

### Task 3 (backend): the resolver applies holidays

**Files:**
- Modify: `app/Modules/Scheduling/Services/ScheduleResolver.php`
- Modify: `app/Modules/Attendance/Contracts/ExpectedShifts.php` (one method; update the `workingDaysBetween` doc note: the hook is now taken)
- Modify: `app/Modules/Scheduling/Controllers/ScheduleCalendarController.php` (`holiday` per day)
- Modify: any test double implementing `ExpectedShifts` (`grep -rn "implements ExpectedShifts" tests app`)
- Test: `tests/Feature/Scheduling/ScheduleResolverHolidayTest.php`, extend `tests/Feature/Scheduling/ScheduleCalendarTest.php`

**Interfaces:**
- Consumes: `OfficialHoliday::datesBetween()`, `WorkSchedule::$observes_holidays`.
- Produces: `ExpectedShifts::holidaysFor(array $employeeIds, string $from, string $to): array<int, array<string, string>>` — employee id → date → holiday name, **only** dates where the holiday removed the person's shift (observing schedule, no change that day).
- Produces: `resolve()` source value `'holiday'` (calendar endpoint), and each calendar day gains `holiday` (name or null).
- Approach: each public entry point (`shiftsFor`, `shiftsWith`, `calendarFor`, `holidaysFor`) loads `datesBetween($from, $to)` once and passes it into `resolve()`; in `resolve()`, after the change branch, take the span's schedule or the default and return `[null, 'holiday']` when it observes holidays and the date is in the map.

- [ ] **Step 1: Write the failing tests** — on holiday 2027-04-01 (a Thursday): `test_an_office_day_on_a_holiday_has_no_shift` (`shiftsFor` lacks the date); `test_the_guard_cycle_keeps_its_shift_on_a_holiday` (assign `GUARD` with `cycle_start_date` 2027-04-01, so the date is a duty day); `test_a_schedule_switched_off_ignores_holidays` (`OFFICE` with `observes_holidays=false` keeps the shift); `test_a_change_on_a_holiday_wins` (a `ShiftChange` putting the DAY shift on 04-01 → expected); `test_working_days_between_skips_the_holiday` (03-27 Sat → 04-01 Thu: 5 working days, not 6); `test_holidays_for_names_only_the_days_it_took` (office → `['2027-04-01' => 'name']`; guard → `[]`; changed day → absent); `test_a_range_cuts_a_holiday` (holiday 03-30→04-02, `holidaysFor(…,'2027-04-01','2027-04-30')` has 04-01 and 04-02 only); calendar: `test_the_calendar_shows_the_holiday` (day 04-01: `shift` null, `source` 'holiday', `holiday` name).
- [ ] **Step 2: Run** `php artisan test --filter="ScheduleResolverHolidayTest|ScheduleCalendarTest"` → FAIL.
- [ ] **Step 3: Implement** as in Interfaces.
- [ ] **Step 4: Run** the filter → PASS; then `php artisan test` → green (no reader changed, so every attendance, leave and `/me` test must still pass as it was).
- [ ] **Step 5: Stop.**

---

### Task 4 (backend): attendance names the holiday; leave and the clock follow

**Files:**
- Modify: `app/Modules/Attendance/Support/DayFacts.php` (`public ?string $holiday = null`)
- Modify: `app/Modules/Attendance/Services/AttendanceDays.php` (one `holidaysFor` call per batch; set `holiday` on `Off` days)
- Modify: `app/Modules/Attendance/Services/AttendanceReportService.php` (the day-grid row gains `'holiday' => $day->holiday`)
- Modify: `docs/API_DOCUMENTATION.md` (grid day field, the calendar's `source: holiday`), `docs/START_HERE.md` (§10 item 0: piece 1 built; route and permission counts), `docs/EMPLOYEE_APP_V1_WORK_ORDER.md` §8 (a dated entry: what changed, deploy = `migrate` + `db:seed --class=PermissionSeeder`, then give HR's role `holidays.manage`)
- Test: `tests/Feature/Attendance/HolidayAttendanceTest.php`, `tests/Feature/Leave/LeaveOnHolidaysTest.php`

**Interfaces:**
- Consumes: Task 3's `holidaysFor()`.
- Produces: grid and `/api/me/attendance/days` day key `holiday` (string|null), set only when `status` is `Off` because of a holiday.

- [ ] **Step 1: Write the failing tests** — attendance: `test_a_holiday_is_off_with_its_name_not_absent` (office employee, no record on 04-01 → status Off (7), `holiday` = name; monthly report: `absent_days` 0, `off_days` +1); `test_a_check_in_on_a_holiday_is_outside_schedule`; `test_a_holiday_added_later_keeps_a_recorded_day_present` (check-in and out on 04-01, then the holiday is created → state CheckedOut, record untouched); `test_the_shift_clock_sends_no_reminder_on_a_holiday_for_office_staff_but_does_for_guards` (follow `ShiftClockTest`); leave: `test_a_leave_across_a_holiday_charges_one_day_fewer` (Sat 03-27 → Thu 04-01: `requested_days` 5); `test_a_leave_filed_before_the_holiday_keeps_its_days` (filed at 6, holiday added, row still 6, balance unchanged); `test_a_leave_wholly_on_holidays_is_refused_as_having_no_working_day` (422, «الفترة المحددة لا تتضمن أيام عمل.» — the message `LeaveOnSchedulesTest::test_a_leave_on_a_friday_alone_is_refused` already pins; follow that file's `assign()`/`file()` helpers).
- [ ] **Step 2: Run** `php artisan test --filter="HolidayAttendanceTest|LeaveOnHolidaysTest"` → FAIL (the `holiday` key and the late-holiday case; the leave and clock cases may already pass through Task 3 — keep them as regression tests).
- [ ] **Step 3: Implement** `DayFacts::$holiday`, the batched call in `AttendanceDays::for()`, the grid key.
- [ ] **Step 4: Run** the filter → PASS; then the whole gate: `php artisan test`, `vendor/bin/pint --test`.
- [ ] **Step 5: Regression by hand** — walk `docs/ATTENDANCE_END_TO_END_TEST_SCENARIOS.md`'s office-day and guard scenarios with `php artisan dev:clock` on a holiday date (spec §10); record the result in the work order entry.
- [ ] **Step 6: Document** as listed in Files.
- [ ] **Step 7: Stop.**

---

### Task 5 (dashboard): the holidays screen

**Files (`../erp-dashboard`):**
- Create: `src/sections/scheduling/Holidays.jsx`, `src/sections/scheduling/HolidayFormModal.jsx`
- Create: `src/sections/scheduling/holidaysView.js`, `src/sections/scheduling/holidaysView.test.js`
- Modify: `src/data/Routingdata.jsx` (route `scheduling/holidays`, `requiredPermissions: ["holidays.manage"]`), `src/data/Sidemenudata.jsx` (item «العطل الرسمية» beside the scheduling items), `src/data/permissionsCatalog.js` (`holidays.manage` «إدارة العطل الرسمية» in the scheduling group)

**Interfaces:**
- Consumes: Task 2's endpoints through `api` (`src/redux/api`), errors through `parseApiError`, toasts through `toastNotify` — as `ScheduleFormModal.jsx` does.
- Produces (pure, tested): `holidayDays(startsOn, endsOn): number` (inclusive); `holidaySpanLabel(h): string` (one day → the date; else «من … إلى …»); `toHolidayBody(form): {name, starts_on, ends_on}` (trimmed name).

- [ ] **Step 1: Write the failing tests** in `holidaysView.test.js` — `holidayDays('2027-03-30','2027-04-02') === 4`; same day → 1; across a month and a year end; the label for one day and for a span; `toHolidayBody` trims.
- [ ] **Step 2: Run** `npm test` → FAIL.
- [ ] **Step 3: Implement** the helpers; then the screen: a year picker (default this year), a table (name, span, days), add / edit in the modal, delete with confirmation; the server's 422 message shown in the modal as the other scheduling forms do.
- [ ] **Step 4: Run** `npm test`, the build, eslint on the touched files → green.
- [ ] **Step 5: Stop.**

---

### Task 6 (dashboard): the schedule switch, the calendar and the grid

**Files (`../erp-dashboard`):**
- Modify: `src/sections/scheduling/ScheduleFormModal.jsx`, `src/sections/scheduling/schedulingPayload.js` (+ its test)
- Modify: `src/sections/scheduling/calendarCells.js` (+ its test), `src/sections/scheduling/CalendarGrid.jsx`
- Modify: `src/data/attendanceEnums.js` (+ a test), `src/sections/attendance/EmployeeAttendance.jsx`
- Modify: the dashboard's `docs/MANUAL_DASHBOARD_TEST_SCENARIOS.md` (three cases: add a holiday; office grid shows it, guard's does not; switch a schedule off)

**Interfaces:**
- Consumes: `observes_holidays` on schedules (Task 1), `source: 'holiday'` and `holiday` on calendar days (Task 3), `holiday` on grid days (Task 4).
- Produces: `toScheduleBody` carries `observes_holidays`; the form's default for a new schedule follows the kind (weekly checked, cycle unchecked) until the user touches the switch; `sourceClass('holiday') === 'sched-holiday'`; `dayStatusText(day): string` in `attendanceEnums.js` — «عطلة رسمية: {name}» when `day.holiday`, else the status label.

- [ ] **Step 1: Write the failing tests** — `schedulingPayload.test.js`: the body carries `observes_holidays`; `calendarCells.test.js`: `sourceClass('holiday')`; a new `attendanceEnums.test.js`: `dayStatusText({status: 7, holiday: 'عيد الفطر'}) === 'عطلة رسمية: عيد الفطر'`, and without `holiday` → «عطلة».
- [ ] **Step 2: Run** `npm test` → FAIL.
- [ ] **Step 3: Implement** the switch «تُطبَّق عليه العطل الرسمية» on the form, the calendar cell's class and the holiday's name as its tooltip/text, the grid's status text through `dayStatusText`; a `.sched-holiday` style beside the other `sched-*` classes.
- [ ] **Step 4: Run** `npm test`, the build, eslint → green.
- [ ] **Step 5: Browser walk** against the local API as HR (navigate in-app; a reload signs out): add a holiday; the calendar and an office employee's grid show it; a guard's do not; switch `OFFICE` off and back. Record it in the manual scenarios file.
- [ ] **Step 6: Stop** — both repositories' changes left for the owner's review.
