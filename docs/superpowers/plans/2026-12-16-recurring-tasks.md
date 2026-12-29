# Recurring tasks (piece 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A manager sets up a weekly or monthly task once. Each occurrence then appears by itself, as an ordinary task, ahead of its due date. The series stops itself when its assignee leaves or its assigner no longer manages them, and tells the assigner.

**Architecture:** A new table `task_series`, and a nullable `series_id` on `tasks`.
- **Dates:** which due dates a series has is one pure class, `SeriesSchedule`.
- **Generation:** one service, `OccurrenceGenerator`, run by the 08:00 command and right after a series is created. It locks the series row; a unique index `(series_id, original_due_date)` makes a second run harmless.
- **Occurrences:** each is made by `TaskCreation`, the same path a manager's task takes. Everything piece 2 does for a task applies to it unchanged.

**Tech Stack:** Laravel 12 and PHP 8.3. Tests are PHPUnit on SQLite `:memory:`, and Pint must be clean.

**Spec:** `docs/superpowers/specs/2026-12-13-tasks-design.md`. This piece covers §5.7, §8, `series_id` of §5.1, `task.series_stopped` of §11, and the series rows of §13. Where this plan and the spec disagree, the spec wins.

**Branch:** `recurring-tasks`, cut from `tasks-core` (commit `ffdcf40`). Neither piece 1 nor piece 2 is on `main` yet.

## Global Constraints

Piece 2's constraints hold unchanged (plan `2026-12-15-tasks-core.md`, Global Constraints). In short:
- **Module and files.** The module is `app/Modules/Tasks`, under `/api/tasks`, with middleware `auth:sanctum` and `audit`. Migrations go in `database/migrations/Tasks/`, one per table or change. Commands go in `app/Console/Commands/`.
- **No new permission.**
- **Dates are company dates.** Today is `AttendanceCalendar::today()`; never `now()->toDateString()`. A due date is a date.
- **Files** go through `AttachmentStore::store($file, $model, $user)`: up to 10 files, each ≤ 20480 KB, of the announcement types, with message «المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.» (`TaskAttachmentRules`).
- **Notifications** go through `TaskNotifier`. Every type is a `NotificationEventCatalogue` constant whose title is its label.
- **Refusals** are Arabic `TaskException`s: 403 for the wrong person, 422 for the wrong state, 404 for a file that is not this series' or task's.
- **No commits.** The owner commits (standing rule). Each task ends with a checkpoint: its tests, Pint, and nothing staged.

**The owner's answers for this piece** (2026-12-16; add them to the spec's §15 as Q8–Q11 in Task 6):

| # | Question | Answer |
|---|---|---|
| Q8 | An assignee **suspended** (موقوف) | Their occurrences are **skipped and the series resumes** when they are active again. Skipped dates are never made up. Only termination, deletion, or the assigner no longer managing them stops the series |
| Q9 | Files on the series | **Stored once on the series, shown and downloadable on every occurrence**. The assigner changes them on the series |
| Q10 | Changing the assignee | **No.** Stop the series and create another |
| Q11 | When occurrences are generated | **08:00 company time**, with the reminders (generation first) |

## Decisions this plan takes that the spec leaves open

These follow from the spec and the earlier rulings. Each is pinned by a test in the task named.

| # | Decision | Task |
|---|---|---|
| E1 | **No back-filling.** An occurrence is made only for a due date that is today or later (D1). Dates the command missed (a server down for days) are passed over, and `last_generated_due` moves past them | 3 |
| E2 | **Creating a series generates at once** any occurrence already inside its lead window, so the first one does not wait for the next morning | 4 |
| E3 | **The self-stop is checked every run** for every series that is not stopped, not only when an occurrence is due. Once stopped, a series is never checked again, so the assigner is told once | 3 |
| E4 | **The checks:** <br>• Assignee deleted, or status منتهي الخدمة → **stop**, reason `assignee_left`. <br>• Assigner deleted, or no longer the manager of a unit whose subtree holds the assignee's **current** unit → **stop**, reason `assigner_cannot_assign`. <br>• Assignee suspended, or their account inactive → **skip** (Q8). <br>A terminated assigner who still holds the post keeps the series (the chain's rule, as in piece 2) | 3 |
| E5 | A collaborator who is no longer active with an account at generation is **left off that occurrence**, silently. The series keeps them for later occurrences | 3 |
| E6 | **Who:** <br>• Create: a unit's manager, for someone they may assign (`TaskPeople::canAssign`). <br>• See: the assigner, a manager whose subtree holds the series' unit, المدير العام. <br>• Edit and files: the assigner, while it is not stopped. <br>• Stop: the assigner or المدير العام (as cancelling, Q3). <br>• The assignee sees the occurrences, not the series | 4 |
| E7 | `starts_on` is today or later and cannot be edited. `ends_on` is null, or ≥ `starts_on` and ≥ today | 4 |
| E8 | A manual stop takes **no reason**. A self-stop records its reason, shown on the series and in the notification. The spec's "event" for a self-stop is this record on the series (`stopped_at`, `stop_reason`, `stopped_by` null): `task_events` belongs to tasks, and a series has no log of its own | 3, 4 |
| E9 | The series' `department_id` is the assignee's unit when the series was created, and decides who sees it. Each occurrence takes the assignee's unit **at generation**, as any task does | 1, 3 |
| E10 | Weekday numbering follows Carbon's `dayOfWeek`: 0 الأحد … 6 السبت. A due date on a day the assignee does not work is left to the effective due date (§7); nothing here moves it | 2 |

## Review Focus

These are the conditions most likely to hurt a person if they ship wrong. Each has its test in the task named:

- **The month's end.** Day 31 gives 2027-02-28, 2028-02-29 and 2027-04-30, never a skipped month and never two occurrences in one month. Test in Task 2: `test_a_monthly_day_past_the_months_end_is_its_last_day`.
- **Twice the same day.** Creating a series, then the 08:00 run, then a second run, makes **one** occurrence per due date. Test in Task 3: `test_running_twice_makes_one_occurrence`.
- **A suspension.** It skips without stopping, and the series resumes when the person is active again. A termination stops the series and tells the assigner once, not every morning. Test in Task 3: `test_a_suspended_assignee_is_skipped_and_resumes` and `test_a_terminated_assignee_stops_the_series_once`.
- **Editing changes only what is not generated yet.** The occurrence already made keeps its title. A new weekday applies from the next due date after `last_generated_due`. Test in Task 4: `test_an_edit_leaves_generated_occurrences_alone`.
- **A series file reached from an occurrence.** A viewer of the occurrence downloads it; a file of another series through this task is 404. Test in Task 5: `test_series_files_show_on_every_occurrence`.

---

### Task 1: The series table and model

**Files:**
- Create: `database/migrations/Tasks/2026_12_16_100000_create_task_series_table.php`
- Create: `database/migrations/Tasks/2026_12_16_100100_add_series_id_to_tasks_table.php`
- Create: `app/Modules/Tasks/Enums/TaskFrequency.php`: Weekly 1 «أسبوعية», Monthly 2 «شهرية», with `label()`.
- Create: `app/Modules/Tasks/Enums/SeriesStopReason.php`: string cases `assignee_left` «انتهت خدمة المنفّذ» and `assigner_cannot_assign` «لم يعد المُسند مديراً للمنفّذ», with `label()`.
- Create: `app/Modules/Tasks/Models/TaskSeries.php`
- Modify:
  - `app/Modules/Tasks/Models/Task.php`: add `series_id` to fillable, and `series(): BelongsTo`.
  - `app/Providers/AppServiceProvider.php`: morph alias `task_series`.
  - `app/Modules/Auth/Resources/AuditTargetStub.php`: label «مهمة متكررة».
  - `app/Modules/Auth/Resources/AuditLogDetailResource.php`: gate it on `['auth.audit.view']` (D10).
- Test: `tests/Feature/Tasks/TaskSeriesModelTest.php`; the morph-map and audit-stub tests gain the alias.

**Interfaces:**
- Produces:
  - **`task_series` columns:**
    - `title` string(200), `description` text null, `priority` tinyint default 2, `requires_attachment` bool.
    - `assigned_by` FK employees, `assignee_id` FK employees, `department_id` FK departments null.
    - `collaborator_ids` json (default `[]`).
    - `frequency` tinyint, `weekday` tinyint null, `day_of_month` tinyint null.
    - `starts_on` date, `ends_on` date null, `last_generated_due` date null.
    - `stopped_at` timestamp null, `stopped_by` FK users null (nullOnDelete), `stop_reason` string(40) null.
    - Timestamps.
    - Index `(assigned_by, stopped_at)`. No soft deletes: a series is stopped, never deleted.
  - **`tasks.series_id`:** FK `task_series` null (nullOnDelete), and a unique `(series_id, original_due_date)`.
  - **`TaskSeries`:**
    - Casts: the two enums, `collaborator_ids` array, dates as `date`, `stopped_at` datetime.
    - Relations: `assigner`, `assignee`, `department` (withTrashed, as on `Task`), `stopper` (User), `occurrences(): HasMany<Task>` ordered by `original_due_date`, `attachments(): MorphMany`.
    - `isStopped(): bool`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_a_series_keeps_its_schedule_and_its_occurrences(): void
{
    // Create a weekly series (weekday 4) with collaborator_ids [x]; casts give TaskFrequency::Weekly,
    // collaborator_ids === [x], starts_on a Carbon date. A task with series_id set appears in occurrences.
}
public function test_one_occurrence_per_series_and_due_date(): void
{
    // Two Task rows with the same series_id and original_due_date → QueryException (unique).
    // Two tasks with series_id null and the same date are fine.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter="TaskSeriesModelTest|MorphMapTest|AuditTargetStubTest"`
Expected: FAIL. `TaskSeries` does not exist.

- [ ] **Step 3: Implement the migrations, the enums, the model and the alias.**

- [ ] **Step 4: Run them to see them pass**

Run: the same command. Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 2: The schedule

**Files:**
- Create: `app/Modules/Tasks/Support/SeriesSchedule.php`
- Test: `tests/Feature/Tasks/SeriesScheduleTest.php`

**Interfaces:**
- Consumes: `TaskSeries` (Task 1).
- Produces `SeriesSchedule` (no dependencies; plain methods):
  - `dueDates(TaskSeries $series, string $from, string $to): array<int, string>`, ascending.
    - These are the dates in `[$from, $to]` that match the series and lie within `[starts_on, ends_on ?? ∞]`.
    - Weekly: the dates whose `dayOfWeek` is `weekday`.
    - Monthly: in each month, `min(day_of_month, daysInMonth)`.
  - `leadDays(TaskFrequency $frequency): int`: Weekly 6, Monthly 7 (spec §8, Q5).
  - `nextDue(TaskSeries $series): ?string`. This is the first due date after `last_generated_due` (or from `starts_on` when null) within `ends_on`, looking at most 400 days ahead. It is null when the series is stopped or has ended.

- [ ] **Step 1: Write the failing tests**

```php
public function test_weekly_dates_fall_on_the_weekday_within_start_and_end(): void
{
    // weekday 4 (Thursday), starts_on 2027-03-15, ends_on 2027-04-01:
    // dueDates(s, '2027-03-01', '2027-04-30') === ['2027-03-18','2027-03-25','2027-04-01']
}
public function test_a_monthly_day_past_the_months_end_is_its_last_day(): void
{
    // day_of_month 31, starts_on 2027-01-01:
    // dueDates(s, '2027-01-01', '2027-04-30') === ['2027-01-31','2027-02-28','2027-03-31','2027-04-30']
    // and for 2028-02: ['2028-02-29']
}
public function test_the_lead_is_six_days_weekly_and_seven_monthly(): void {}
public function test_next_due_follows_the_last_generated_and_ends(): void
{
    // weekly Thursday, last_generated_due 2027-03-18 → nextDue '2027-03-25';
    // ends_on 2027-03-20 → null; stopped → null.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=SeriesScheduleTest`
Expected: FAIL. The class does not exist.

- [ ] **Step 3: Implement `SeriesSchedule`** with `CarbonImmutable`, walking day by day for weekly and month by month for monthly.

- [ ] **Step 4: Run them to see them pass**

Run: the same command. Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 3: Generating occurrences, the self-stop, the command

**Files:**
- Create: `app/Modules/Tasks/Services/OccurrenceGenerator.php`
- Create: `app/Console/Commands/GenerateTaskOccurrences.php` (`tasks:generate-occurrences`)
- Modify:
  - `TaskCreation`: add `createOccurrence`.
  - `TaskPeople`: add `manages` and `isOnDuty`. `canAssign` becomes `manages && isOnDuty`, and `canCollaborate` becomes `isOnDuty`, with no change in behaviour.
  - `TaskNotifier`: add `seriesStopped`.
  - The catalogue: `TASK_SERIES_STOPPED = 'task.series_stopped'` «توقفت مهمة متكررة».
  - `routes/console.php`: schedule `tasks:generate-occurrences` at 08:00 in the attendance timezone, written **above** `tasks:daily-reminders` so it runs first (Q11).
- Test: `tests/Feature/Tasks/OccurrenceGenerationTest.php`. Add a `series(Employee $assigner, Employee $assignee, array $input = []): TaskSeries` helper to `TaskFixtures`, inserting the row directly in this task (Task 4 switches it to the service). Its defaults: weekly, weekday 4, starts_on today (2027-03-15), title «تقرير أسبوعي».

**Interfaces:**
- Consumes: `SeriesSchedule` (Task 2); `TaskPeople`, `TaskCreation`, `TaskNotifier` (piece 2).
- Produces:
  - `TaskPeople::manages(Employee $manager, Employee $employee): bool`. True when the manager is not deleted, manages a unit, and the employee's current unit is in its subtree. Never true for oneself.
  - `TaskPeople::isOnDuty(Employee $employee): bool`. True when the status is نشط and the account is active.
  - `TaskCreation::createOccurrence(TaskSeries $series, string $due): Task`.
    - Same fields as `create`, taken from the series. `due_date` and `original_due_date` are `$due`. `series_id` is set. `department_id` is the assignee's **current** unit (E9).
    - The collaborators are the series' `collaborator_ids` that pass `canCollaborate` and are not a party (E5).
    - No files are copied (Q9; Task 5 shows the series' files).
    - Event `created` with actor null and data `{series_id}`.
    - Then `TaskNotifier::assigned` and `::collaboratorsAdded`, as for any task (§11).
  - `OccurrenceGenerator::forSeries(TaskSeries $series, string $today): array{generated: int, skipped: int, stopped: bool}`. In one transaction that locks the series row and re-reads it:
    1. If stopped, return zeros.
    2. Apply the stop checks of E4 in that order. On a stop, set `stopped_at` now, `stop_reason`, `stopped_by` null, and return. The notification goes after the commit.
    3. Compute `$dates = dueDates(series, max(today, last_generated_due + 1 day), today + leadDays)`. Dates before today are never in the window (E1).
    4. For each date: when the assignee is not on duty, count a skip (Q8, E4); otherwise `createOccurrence`. Either way, `last_generated_due` becomes that date.
    5. Also raise `last_generated_due` to the day before the window when it is older, so dates passed over stay passed.
  - `OccurrenceGenerator::run(string $today): array{generated: int, skipped: int, stopped: int}`. It walks every series not stopped, with `chunkById(200)`, and calls `forSeries`. A failure on one series is reported with `report($e)` and does not stop the others.
  - `TaskNotifier::seriesStopped(TaskSeries $series)`: to the assigner, body «{title} — {stop_reason label}», reference the series.
  - The command prints `generated: N, skipped: N, stopped: N`.

- [ ] **Step 1: Write the failing tests** (now Monday 2027-03-15; weekly Thursday unless said). `generateOn($date)` is a test helper calling `app(OccurrenceGenerator::class)->run($date)` after setting the test clock to that date at 08:00. **Never name it `run`**: PHPUnit's `TestCase::run()` is final.

```php
public function test_an_occurrence_appears_six_days_ahead(): void
{
    // starts_on 2027-03-15, weekday 4: generateOn('2027-03-15') generates the 03-18 one
    // (inside 6 days), not 03-25. generateOn('2027-03-19') generates 03-25.
    // The task: series_id, title, original_due_date 03-18, department = staff's unit,
    // a 'created' event with actor null and data ['series_id' => id]; staff gets task.assigned.
}
public function test_a_monthly_occurrence_appears_seven_days_ahead(): void
{
    // day_of_month 22: generateOn('2027-03-14') → none; generateOn('2027-03-15') → the 03-22 one.
}
public function test_running_twice_makes_one_occurrence(): void
{
    // generateOn twice the same day → one task, one task.assigned; last_generated_due 2027-03-18.
}
public function test_missed_days_are_not_back_filled(): void
{
    // last_generated_due 2027-03-04 (two Thursdays missed); generateOn('2027-03-15') makes only 03-18.
}
public function test_a_suspended_assignee_is_skipped_and_resumes(): void
{
    // staff suspended: generateOn('2027-03-15') → skipped 1, generated 0, not stopped;
    // staff active again: generateOn('2027-03-19') → the 03-25 one; there is never a 03-18 one.
}
public function test_a_terminated_assignee_stops_the_series_once(): void
{
    // staff terminated: generateOn → stopped, stop_reason assignee_left, stopped_by null;
    // the assigner (headA1) gets one task.series_stopped whose body has «انتهت خدمة المنفّذ»;
    // a second generateOn sends nothing more.
}
public function test_a_series_stops_when_the_assigner_no_longer_manages_the_assignee(): void
{
    // staff moves to unit b: generateOn → stopped, assigner_cannot_assign.
}
public function test_an_unavailable_collaborator_is_left_off(): void
{
    // collaborator_ids [staffB, staff2]; staff2 suspended → the occurrence has staffB only;
    // the series still lists both.
}
public function test_the_command_runs_at_eight_before_the_reminders(): void
{
    // the 'tasks:generate-occurrences' event: '0 8 * * *', the attendance timezone,
    // and its index in Schedule::events() is lower than the reminders'.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=OccurrenceGenerationTest`
Expected: FAIL. `OccurrenceGenerator` does not exist.

- [ ] **Step 3: Implement** the `TaskPeople` methods, `createOccurrence`, the generator, the notifier method, the catalogue constant, the command and the schedule line.

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS. Piece 2's tests still pass after the `TaskPeople` refactor.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 4: The series API

**Files:**
- Create:
  - `app/Modules/Tasks/Services/TaskSeriesService.php`
  - `app/Modules/Tasks/Requests/StoreSeriesRequest.php`, `UpdateSeriesRequest.php`, `SeriesIndexRequest.php`
  - `app/Modules/Tasks/Resources/TaskSeriesResource.php`
  - `app/Modules/Tasks/Controllers/TaskSeriesController.php`
- Modify:
  - `app/Modules/Tasks/routes.php`.
  - `TaskFixtures::series()`, which now goes through the service.
- Test: `tests/Feature/Tasks/TaskSeriesApiTest.php`

**Interfaces:**
- Consumes: `OccurrenceGenerator::forSeries` (Task 3), `SeriesSchedule::nextDue` (Task 2), `TaskCreation::collaborators`, `TaskPeople`, `AttachmentStore`.
- Produces routes, each registered before `/{task}`:

| Method | Path | Who | 2xx message |
|---|---|---|---|
| GET | `/api/tasks/series` | visible (E6) | — |
| POST | `/api/tasks/series` | a unit's manager | 201 «تم إنشاء المهمة المتكررة.» |
| GET | `/api/tasks/series/{series}` | visible | — |
| PATCH | `/api/tasks/series/{series}` | the assigner | «تم تعديل المهمة المتكررة.» |
| POST | `/api/tasks/series/{series}/stop` | the assigner or المدير العام | «تم إيقاف المهمة المتكررة.» |
| POST | `/api/tasks/series/{series}/attachments` | the assigner | «تم تحديث مرفقات المهمة المتكررة.» |
| DELETE | `/api/tasks/series/{series}/attachments/{attachment}` | the assigner | the same |
| GET | `/api/tasks/series/{series}/attachments/{attachment}` | visible | the file (404 if not this series') |

  - **Create** (multipart). The fields are those of `StoreTaskRequest` without `due_date`, plus:
    - `frequency`: required, 1 or 2 — «التكرار أسبوعي أو شهري فقط.»
    - `weekday`: required_if weekly, 0–6 — «حدد يوم الأسبوع.» · «يوم الأسبوع غير صالح.»; prohibited when monthly — «لا يُحدد يوم الأسبوع لتكرار شهري.»
    - `day_of_month`: required_if monthly, 1–31 — «حدد يوم الشهر.» · «يوم الشهر بين 1 و31.»; prohibited when weekly — «لا يُحدد يوم الشهر لتكرار أسبوعي.»
    - `starts_on`: required, `Y-m-d`, ≥ today — «تاريخ البدء مطلوب.» · «لا يمكن أن يبدأ التكرار قبل اليوم.»
    - `ends_on`: nullable, ≥ `starts_on` — «تاريخ الانتهاء قبل تاريخ البدء.»
    - `canAssign` failing → 403 «لا يمكنك إسناد مهمة إلى هذا الموظف.» Collaborators as on a task.
    - Files go on the series. Then `forSeries(today)` runs (E2).
  - **Edit** (JSON): `title`, `description`, `priority`, `requires_attachment`, `collaborator_ids` (replaces the list), `frequency` with its `weekday` or `day_of_month`, `ends_on` (null clears; ≥ today and ≥ `starts_on`).
    - `assignee_id` is prohibited — «لا يتغير المنفّذ؛ أوقف التكرار وأنشئ غيره.» (Q10).
    - `starts_on` is prohibited — «لا يتغير تاريخ البدء.» (E7).
    - A stopped series → 422 «هذا التكرار متوقف.».
    - Generated occurrences are never touched.
  - **Stop:** a stopped series → 422 «هذا التكرار متوقف.». Sets `stopped_at` and `stopped_by` (the user), with `stop_reason` null (E8).
  - **Visibility:** a series the caller may not see → 403 «لا يمكنك الاطلاع على هذا التكرار.». The wrong actor on a write → 403 «لا تملك صلاحية هذا الإجراء على هذه المهمة.».
  - **List filters:** `view` = `assigned_by_me` | `unit`; `state` = `active` | `stopped` | `ended`; `assignee_id`; `per_page`. Newest first.
  - **`TaskSeriesResource`:**
    - `id`, `title`, `description`, `priority {value,label}`, `requires_attachment`.
    - `assigner`, `assignee` (stubs), `department {id,name}`, `collaborators` (stubs).
    - `frequency {value,label}`, `weekday`, `day_of_month`, `starts_on`, `ends_on`.
    - `last_generated_due`, `next_due`.
    - `state`: `active` | `stopped` | `ended`. `ended` = not stopped and `next_due` null.
    - `stopped_at`, `stopped_by` (stub or null), `stop_reason {value,label}` or null.
    - `occurrences_count`, `attachments` (each with `download_url` `/api/tasks/series/{id}/attachments/{a}`).
    - `abilities {can_edit, can_stop}`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_a_manager_creates_a_series_and_its_first_occurrence_appears(): void
{
    // headA1 POSTs weekly weekday 4 starts_on 2027-03-15 with a file → 201,
    // data.state 'active', data.next_due '2027-03-25', data.last_generated_due '2027-03-18',
    // data.attachments count 1; staff has one task with series_id and got task.assigned (E2).
}
public function test_daily_and_bad_schedules_are_refused(): void
{
    // frequency 3 → «التكرار أسبوعي أو شهري فقط.»; weekly without weekday → «حدد يوم الأسبوع.»;
    // monthly with weekday → «لا يُحدد يوم الأسبوع لتكرار شهري.»; day_of_month 32 → «يوم الشهر بين 1 و31.»;
    // starts_on yesterday → «لا يمكن أن يبدأ التكرار قبل اليوم.»; outside the subtree → 403.
}
public function test_an_edit_leaves_generated_occurrences_alone(): void
{
    // after the 03-18 occurrence: PATCH title 'جديد', weekday 1 → the 03-18 task keeps its title;
    // next_due '2027-03-22'; generateOn('2027-03-16') makes the 03-22 one titled 'جديد'.
}
public function test_the_assignee_and_start_cannot_be_changed(): void
{
    // PATCH assignee_id → «لا يتغير المنفّذ؛ أوقف التكرار وأنشئ غيره.»; starts_on → «لا يتغير تاريخ البدء.»
}
public function test_the_assigner_or_the_general_manager_stops_and_nothing_more_is_made(): void
{
    // headA → 403; gm → 200, state 'stopped', stopped_by gm's stub, stop_reason null;
    // the generated occurrence stays open; generateOn('2027-03-19') makes nothing;
    // PATCH or stop again → «هذا التكرار متوقف.».
}
public function test_who_sees_series(): void
{
    // headA1 and headA (above) and gm see it; staff (the assignee) and headB get 403
    // «لا يمكنك الاطلاع على هذا التكرار.»; the list: headA1 view=assigned_by_me has it,
    // headA view=unit has it, headB's list is empty; state=stopped filters.
}
public function test_series_files_are_added_and_removed_by_the_assigner(): void
{
    // POST attachments → count 2; DELETE one → count 1; headA (above) POST → 403;
    // GET a file of another series through this one → 404.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskSeriesApiTest`
Expected: FAIL (404 on the routes).

- [ ] **Step 3: Implement** the service, the requests, the resource, the controller and the routes, then switch `TaskFixtures::series()` to the service.

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 5: Occurrences show their series

**Files:**
- Modify:
  - `TaskResource`: add `series_id`.
  - `TaskDetailResource`: add `series` — `{id, frequency {value,label}, state}` or null — and append the series' files to `attachments`. The series' files come after the task's own, each with the task-scoped `download_url`.
  - `TaskDetailResource::RELATIONS`: add `series.attachments`.
  - `TasksIndexRequest` and `TaskQueries::index`: add a `series_id` filter.
  - `TaskAttachmentController`: also accept `attachable_type` `task_series` when `attachable_id` equals the task's `series_id`.
- Test: `tests/Feature/Tasks/OccurrenceReadTest.php`

**Interfaces:**
- Consumes: Tasks 1, 3, 4.
- Produces: `GET /api/tasks?series_id=` (within what the caller sees), and `data.series` and the series files on an occurrence.

- [ ] **Step 1: Write the failing tests**

```php
public function test_series_files_show_on_every_occurrence(): void
{
    // a series with a file and two occurrences (03-18, 03-25): staff GETs each → attachments contain
    // the series file with download_url /api/tasks/{task}/attachments/{file}; the GET streams 200;
    // headB (no view) → 403; another series' file through this task → 404.
}
public function test_the_list_filters_by_series_and_the_row_names_it(): void
{
    // GET /api/tasks?series_id={id} as headA1 → the two occurrences, data.0.series_id;
    // a plain task's series_id is null and its detail's series is null.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=OccurrenceReadTest`
Expected: FAIL.

- [ ] **Step 3: Implement the changes above.**

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 6: The docs and the full run

**Files:**
- `docs/API_DOCUMENTATION.md`:
  - A new **§22.11 «Recurring tasks — المهام المتكررة»**: who (E6), the schedule rules with every message, each route with its example, the generation and the lead days, skips and stops (Q8, E1–E5), and the owner's answers Q8–Q11.
  - `task.series_stopped` in §22.9 and §6.
  - `series_id` and `series` in §22.2 and §22.4, and the series file in §22.8.
  - Quick-reference rows.
- `postman/Alraqi-ERP.postman_collection.json`: a «Tasks - recurring» folder and a `seriesId` variable, inserted textually with the script approach of piece 2 (append before the final `\n\t]\n}`). Check the diff is additions only.
- `docs/EMPLOYEE_APP_V1_WORK_ORDER.md` §8: a dated entry covering what was built, the deploy (`migrate`), what was checked, and what was not (the screens, piece 5).
- `docs/START_HERE.md` §10 item 0: one sentence for piece 3.
- The spec:
  - The status line gains «piece 3 built».
  - §15 gains Q8–Q11.
  - §5.7 names `stop_reason`.

- [ ] **Step 1: Write the docs** above.

- [ ] **Step 2: The full run**

Run: `php artisan test > storage/logs/recurring-tasks-suite.log 2>&1; grep -E "FAILED|Tests:" storage/logs/recurring-tasks-suite.log`
Expected: every test passes besides the environment skip. Name any failure in the report (the known flaky `DocumentPrinterTest` cases: rerun them alone).

Run: `vendor/bin/pint --test`
Expected: clean.

Run: `php artisan migrate` on the local MySQL `raqi_erp`
Expected: `task_series` is created and `tasks` gains `series_id`.

Run: `php artisan route:list --path=api/tasks`
Expected: 27 routes (piece 2's 19 and the 8 of Task 4).

- [ ] **Step 3: Checkpoint.** Commit nothing; the owner commits.
