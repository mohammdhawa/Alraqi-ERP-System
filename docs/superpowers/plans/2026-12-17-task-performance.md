# Task performance (piece 4) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Others can read the tasks module.
- **The evaluation** gets two things. First, one summary per employee and period: counted, on time, late, not done, the ratio, and whether the criterion applies. Second, the list of tasks behind that summary.
- **Locking.** When the evaluation approves a period it locks the tasks counted in it, so its figures never change.
- **HR** sees counts and ratios per unit and per employee, and never what a task says.

**Architecture:**
- **One rule for every reader.** A task's result in a period is one pure rule, `TaskOutcome::of()`. The summary, the evidence, the lock and the statistics all read it.
- **`TaskPerformance`** finds the tasks whose counted due date falls in the period. That date is the effective due date (§7), or, once locked, the date stored at the lock. It then tallies them by that rule.
- **`TaskLocks`** stamps `locked_at` and `locked_due` on the tasks it counts.
- **The statistics endpoint** finds the employees in the caller's reach by their current unit, then reads `TaskPerformance::summarise`.

**Tech Stack:** Laravel 12, PHP 8.3, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-13-tasks-design.md`. This piece covers §9 (9.1–9.4), the lock rule of §6, the permission of §4, and the statistics row of §13. Where this plan and the spec disagree, the spec wins, **except** where the owner's answers below change the spec. Task 5 writes those answers into the spec.

**Branch:** `task-performance`, cut from `recurring-tasks` (commit `5a1e479`). Pieces 1–3 are not on `main` yet.

## Global Constraints

Piece 2's constraints hold unchanged (plan `2026-12-15-tasks-core.md`, Global Constraints). In short:
- **Module and files.** The module is `app/Modules/Tasks`, under `/api/tasks`, with middleware `auth:sanctum` and `audit`. Migrations go in `database/migrations/Tasks/`, one per change.
- **Dates are company dates.** Today is `AttendanceCalendar::today()`, never `now()->toDateString()`. A due date is a date.
- **Effective due dates** come from `TaskCalendar::effectiveDues()` only, and the 60-day guard is `TaskCalendar::MAX_DAYS`.
- **Refusals** are Arabic `TaskException`s: 403 for the wrong person, 422 for the wrong state.
- **No commits.** The owner commits (standing rule). Each task ends with a checkpoint: its tests, Pint, and nothing staged.

**One new permission:** `tasks.statistics.view`, «عرض إحصائيات المهام» (spec §4). It is seeded into no role.

**The owner's answers for this piece** (2026-12-17). Task 5 adds them to the spec's §15 as Q13–Q16:

| # | Question | Answer |
|---|---|---|
| Q13 | A task still open when the evaluation locks it | **The work goes on, and its result stays as it was at the lock.**<br>• Still allowed: start, submit, accept, return, comment, edit.<br>• Refused: cancel, delete, extension.<br>• In the locked period it counts as not done, even if it is done later. |
| Q14 | The unit of an employee in the statistics, and whose reach they fall in | Their **current unit**, as in every HR report. A moved employee's whole period goes with them |
| Q15 | An open task whose due date has not passed yet | It is **not counted until its date passes**. It is reported as `upcoming`. A done task counts as soon as it is done. Once the period is over, the answer makes no difference |
| Q16 | Who is listed in the statistics | Only employees **with tasks in the period**. Below 3 counted, a row says `applicable: false` |

## Decisions this plan takes that the spec leaves open

Each is pinned by a test in the task named.

| # | Decision | Task |
|---|---|---|
| F1 | **The outcome rule**, `TaskOutcome::of(Task $task, string $due, string $today)`, applied in this order:<br>1. Cancelled → `cancelled`.<br>2. Locked → judged if it was done by the lock (`done_at ≤ locked_at`), else `not_done`.<br>3. Done → `on_time` if `done_on ≤ due`, else `late`.<br>4. `due < today` → `not_done`.<br>5. Otherwise → `upcoming`.<br>The due date is inclusive: a task due today is `upcoming` (Q15). | 1 |
| F2 | **A locked task is counted by `locked_due`**, the effective due date stored at the lock, and not recomputed. Leave or a holiday added later for a date in an approved period must not move a task out of it. Before the lock, the effective date is computed on every read (§7) | 1 |
| F3 | **`counted`** is `on_time + late + not_done`. `pending_review` is the `not_done` tasks now submitted. `returns` and `extensions_approved` are summed over counted tasks only. `ratio` is `(on_time + 0.5 × late) / counted`, unrounded; it is null when counted is 0. `applicable` is `counted ≥ 3` | 1 |
| F4 | **The evidence** lists counted tasks only, ordered by counted due date, then id. Each task has its live effective due date (with its reason) for display, and `counted_due` for the count | 2 |
| F5 | **`lockThrough(employeeId, to)`** locks every task of the employee that meets all of these:<br>• not locked yet;<br>• not cancelled;<br>• counted due date ≤ `to` (earlier periods included);<br>• its outcome is not `upcoming`.<br>It stores `locked_at = now()` and `locked_due` = the effective date, and records a `locked` event (actor null, `{through}`). Calling it again locks nothing. It returns the number locked | 3 |
| F6 | **A pending extension is withdrawn at the lock**, and its id goes in the `locked` event's data (`withdrawn_extension_id`). No notification is sent. Otherwise a locked task with a pending extension could never be reviewed (piece 2's D3 blocks review while one is pending), and an approval would move a counted date | 3 |
| F7 | **After the lock (Q13):**<br>• Edits and collaborators follow "open" alone.<br>• Start, submit, accept, return and comment ignore the lock.<br>• Cancel, delete, and requesting or deciding an extension are refused with the new message `TaskException::LOCKED` = «اعتُمد تقييم فترة هذه المهمة: لا تُلغى ولا تُحذف ولا يُمدَّد موعدها.»<br>The abilities flags follow the same split. | 3 |
| F8 | **The statistics population (Q14, Q16):** employees in the caller's reach by their **current** `department_id`, departed (soft-deleted) ones included, matching the people filters. A row is listed when `counted + upcoming > 0`. A **unit row** sums the employees whose current unit is that unit itself; the dashboard filters by unit (with its subtree) for a division's total. A `totals` block sums every listed employee | 4 |
| F9 | **The statistics range** follows the attendance reports: `from` and `to`, or `month` (+ `year`); at most 92 days (a quarter); the same Arabic messages (`ReportsOnPeople`). No pagination. Employees are ordered by name, units by name with «no unit» last | 4 |
| F10 | **`tasks.statistics.view`:**<br>• module `tasks`;<br>• **row-scoped**: listed in `PermissionReach::ROW_SCOPED`, because the employee query is filtered by `RequestRowScopes`. A managed-scope grant therefore gives managers their own subtree;<br>• seeded into no role. The deploy gives it to HR's role, company-wide | 4 |
| F11 | **No HTTP route** for the evidence or the lock in this piece. The evaluation exposes them when it is built | — |

## Review Focus

These are the conditions most likely to hurt a person if they ship wrong. Each has its test in the task named:

- **A due date moved across the period's end.** A task due Friday 2027-03-12 (a day off) is effective Saturday 2027-03-13. It counts in the period containing the 13th, and only there. Test in Task 1: `test_the_summary_counts_by_effective_due_date`.
- **Leave approved after the lock.** Leave covering a locked task's due date does not move it out of the approved period. Test in Task 1: `test_a_locked_task_keeps_its_due_and_result_at_the_lock`.
- **A pending extension at the lock.** It is withdrawn, so the task can still be reviewed. Test in Task 3: `test_locking_withdraws_a_pending_extension`.
- **An employee who moved unit mid-period.** The whole period shows in the new unit, and the old unit's scoped grant no longer sees them. Test in Task 4: `test_a_moved_employee_counts_in_their_current_unit_only`.
- **No contents in the statistics.** No title, description or comment appears in the response. Test in Task 4: `test_statistics_hold_no_task_contents`.

---

### Task 1: The outcome rule and the summary

**Files:**
- Create: `database/migrations/Tasks/2026_12_17_100000_add_locked_due_to_tasks_table.php`
- Create: `app/Modules/Tasks/Enums/TaskOutcome.php`
- Create: `app/Modules/Tasks/Services/TaskPerformance.php`
- Modify: `app/Modules/Tasks/Models/Task.php`
- Modify: `tests/Feature/Tasks/Concerns/TaskFixtures.php`
- Test: `tests/Feature/Tasks/TaskPerformanceTest.php`

**Interfaces:**
- Consumes:
  - `TaskCalendar::effectiveDues(Collection<Task>): array<int, EffectiveDue>`, keyed by task id;
  - `TaskCalendar::MAX_DAYS`;
  - `AttendanceCalendar::today(): string`.
- Produces:
  - **The column.** `tasks.locked_due`: a nullable date, after `locked_at`. On the model it is fillable and cast `'date:Y-m-d'`, with `@property ?Carbon $locked_due`.
  - **`enum TaskOutcome: string`.** Cases: `OnTime = 'on_time'`, `Late = 'late'`, `NotDone = 'not_done'`, `Upcoming = 'upcoming'`, `Cancelled = 'cancelled'`.
    - `public static function of(Task $task, string $due, string $today): self` (F1).
    - `public function isCounted(): bool` is true for OnTime, Late and NotDone.
  - **`TaskPerformance::summarise(array $employeeIds, string $from, string $to): array`.** It is keyed by every id given, in the order given. Each row is:
    `array{counted:int, on_time:int, late:int, not_done:int, pending_review:int, upcoming:int, cancelled_excluded:int, returns:int, extensions_approved:int, ratio:?float, applicable:bool}`
  - **The fixture helper** `dueTask(Employee $assigner, Employee $assignee, string $due, array $state = []): Task`. It calls `task()`, then force-fills `due_date` and `original_due_date` to `$due`, and the given state.

- [ ] **Step 1: Write the failing tests.** Today is Monday 2027-03-15 and the office works Saturday to Thursday. The assigner is `headA1` and the assignee is `staff` unless named. "Done" means `status` Done, with `done_on` and `done_at` set.

```php
public function test_the_summary_counts_by_effective_due_date(): void
{
    // dueTask due '2027-03-12' (Friday, off), done_on '2027-03-13':
    // summarise([staff], '2027-03-01', '2027-03-12')[staff]['counted'] === 0
    // summarise([staff], '2027-03-13', '2027-03-31')[staff]: counted 1, on_time 1
}
public function test_on_time_late_and_not_done_give_the_ratio(): void
{
    // due 03-01 done 03-01; due 03-02 done 03-02; due 03-03 done 03-08; due 03-04 open.
    // summarise over March 1–14: counted 4, on_time 2, late 1, not_done 1,
    // ratio 0.625, applicable true
}
public function test_done_after_the_period_is_late_not_undone(): void
{
    // due 03-01, done_on 03-10; period 03-01..03-05 → late 1, not_done 0
}
public function test_a_task_not_yet_due_waits_as_upcoming(): void
{
    // open task due 03-20 → counted 0, upcoming 1 (period March).
    // open task due today 03-15 → upcoming (the date is inclusive).
    // done task due 03-20 with done_on 03-15 → counted, on_time.
}
public function test_cancelled_and_deleted_tasks_are_out(): void
{
    // cancelled, due 03-01 → cancelled_excluded 1, counted 0.
    // soft-deleted, due 03-02 → appears nowhere.
}
public function test_pending_review_is_part_of_not_done(): void
{
    // status Submitted, due 03-01 → not_done 1, pending_review 1
}
public function test_returns_and_approved_extensions_are_summed_over_counted_tasks(): void
{
    // A counted task with 2 returned submissions and 1 approved, 1 rejected extension
    // → returns 2, extensions_approved 1. The same on an upcoming task adds nothing.
}
public function test_fewer_than_three_is_not_applicable_and_every_id_has_a_row(): void
{
    // staff: 2 counted → applicable false.
    // staffB (no tasks) → zeros, ratio null, applicable false.
    // Keys === [staff id, staffB id], in the order given.
}
public function test_a_locked_task_keeps_its_due_and_result_at_the_lock(): void
{
    // due 03-05, locked_at 2027-03-10 10:00, locked_due '2027-03-05', then done
    // (done_on 03-12, done_at 2027-03-12 10:00) → period 03-01..03-05: not_done 1, late 0.
    // Leave approved now covering 03-05 (FakesApprovedLeave::grantLeave) → still counted
    // in 03-01..03-05 by locked_due.
    // A second task done 03-04 (done_at before locked_at), locked → on_time.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskPerformanceTest`
Expected: FAIL. `TaskPerformance` does not exist.

- [ ] **Step 3: Implement.** Write the migration, the model cast, the enum and the fixture helper.

Then write `TaskPerformance::summarise`, with one private reader that both Task 1 and Task 2 use:
- **The query.** It takes the tasks of the ids with `due_date` in `[from − MAX_DAYS, to]`. Soft-deleted tasks are excluded; cancelled ones are kept. It adds counts of returned submissions and approved extensions.
- **The dates.** Effective dues are computed once for all of them.
- **The counted due.** It is `locked_due` when the task is locked, otherwise the effective date.
- **The filter.** It keeps the tasks whose counted due is in `[from, to]`.
- **The outcome.** It applies `TaskOutcome::of(task, countedDue, today)`.

- [ ] **Step 4: Run them to see them pass**

Run: the same command. Expected: PASS (9 tests).

- [ ] **Step 5: Checkpoint.** Run `php artisan test --filter=Tasks` (piece 2 and 3 still pass) and `vendor/bin/pint --test`.

---

### Task 2: The evidence

**Files:**
- Modify: `app/Modules/Tasks/Services/TaskPerformance.php`
- Test: `tests/Feature/Tasks/TaskEvidenceTest.php`

**Interfaces:**
- Consumes: Task 1's private reader and `TaskOutcome`.
- Produces `TaskPerformance::evidence(int $employeeId, string $from, string $to): array<int, array>`. It returns counted tasks only, ordered by `counted_due`, then id. Each item:

```
id, title, status (int), status_label,
due_date, original_due_date,
effective_due  — EffectiveDue::toArray(), live
counted_due    — string
done_on        — ?string
outcome        — 'on_time' | 'late' | 'not_done'
pending_review — bool
locked         — bool
returns        — int
extensions     — list of {from_due_date, requested_due_date, status (int), status_label,
                  reason, decision_note, decided_at (ISO or null)}, by id
```

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_evidence_lists_counted_tasks_with_their_returns_and_extensions(): void
{
    // Due 03-01, done 03-03, 1 return, 1 approved extension from 02-28 to 03-01.
    // Due 03-02, open.
    // evidence(staff, '2027-03-01', '2027-03-14'):
    //   count 2; [0]['outcome'] === 'late'; [0]['returns'] === 1;
    //   [0]['extensions'][0]['status'] === 2; [1]['outcome'] === 'not_done';
    //   [0]['effective_due']['date'] === '2027-03-01'
}
public function test_the_evidence_leaves_out_cancelled_and_upcoming_tasks(): void
{
    // cancelled due 03-01, open due 03-20, done due 03-02 → evidence over March: only the done one
}
public function test_the_evidence_has_only_this_employees_tasks(): void
{
    // staff2's task due 03-01 → absent from evidence(staff, ...)
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskEvidenceTest`
Expected: FAIL. The `evidence` method does not exist.

- [ ] **Step 3: Implement `evidence`** on the reader, with `extensions` eager-loaded.

- [ ] **Step 4: Run them to see them pass.** Expected: PASS (3 tests).

- [ ] **Step 5: Checkpoint.** Pint.

---

### Task 3: The lock, and what a locked task still allows

**Files:**
- Create: `app/Modules/Tasks/Services/TaskLocks.php`
- Modify: `app/Modules/Tasks/Exceptions/TaskException.php` (the `LOCKED` text, F7)
- Modify: `app/Modules/Tasks/Services/TaskAbilities.php` (`for()`, F7)
- Modify: `app/Modules/Tasks/Services/TaskWork.php` (its row-lock helper no longer refuses a locked task)
- Modify: `app/Modules/Tasks/Services/TaskComments.php` (drop `assertNotLocked`)
- Modify: `app/Modules/Tasks/Services/TaskEditing.php` (`openForChange` drops `assertNotLocked`; `cancel` keeps it)
- Unchanged, still refusing: `TaskController::destroy`, `TaskExtensions` (request and decide)
- Modify tests: `tests/Feature/Tasks/TaskCommentsAndFilesTest.php` and `tests/Feature/Tasks/TaskEditCancelTest.php`. They were written to the old rule, under which nothing changed after the lock. Q13 changes that rule, so:
  - `test_a_locked_task_takes_no_comment` becomes `test_a_locked_task_still_takes_a_comment` (201).
  - The locked half of `test_a_done_or_cancelled_or_locked_task_is_not_edited` moves to the new test file as an allowed edit, and the old test is renamed `test_a_done_or_cancelled_task_is_not_edited`.
- Test: `tests/Feature/Tasks/TaskLocksTest.php`

**Interfaces:**
- Consumes: `TaskCalendar::effectiveDues`, `TaskOutcome::of`, `TaskEventType::Locked` (exists), `ExtensionStatus::Withdrawn`.
- Produces: `TaskLocks::lockThrough(int $employeeId, string $to): int`, run in one transaction with the candidate rows locked for update.

- [ ] **Step 1: Write the failing tests**

```php
public function test_lock_through_locks_the_counted_tasks_up_to_the_date(): void
{
    // staff has these tasks:
    //   due 03-04, done;
    //   due 03-05, open;
    //   due 03-12 (Friday) → effective 03-13;
    //   cancelled, due 03-01.
    // staff2 has a task due 03-01.
    // lockThrough(staff, '2027-03-12') === 2.
    // The two tasks get locked_at set and locked_due '2027-03-04' / '2027-03-05'.
    // The others keep locked_at null. Each locked task has one 'locked' event with data {through: '2027-03-12'}.
}
public function test_locking_twice_locks_nothing_more(): void
{
    // The second call returns 0, and locked_at is unchanged.
}
public function test_a_task_not_yet_due_is_left_unlocked(): void
{
    // lockThrough(staff, '2027-03-31'): open due 03-20 → unlocked; done due 03-20 → locked
}
public function test_locking_withdraws_a_pending_extension(): void
{
    // An open task due 03-05 with a pending extension → after the lock the extension is Withdrawn,
    // the event data has withdrawn_extension_id, and headA1 can return/accept a later submission.
}
public function test_a_locked_task_is_still_worked_reviewed_edited_and_commented(): void
{
    // Through HTTP: staff starts it, submits it and comments (201);
    // headA1 edits the title (200) and accepts it (200).
    // The task then counts as not_done in the locked period (TaskPerformance).
}
public function test_a_locked_task_is_neither_cancelled_deleted_nor_extended(): void
{
    // These are each 422 with TaskException::LOCKED:
    //   cancel by headA1;
    //   delete (seen_at null);
    //   an extension request by staff;
    //   a decision by headA1 on a pending extension. The lock withdraws pending ones,
    //     so insert this one directly after the lock to reach the check.
}
public function test_a_locked_tasks_abilities_follow_the_lock(): void
{
    // GET /api/tasks/{id} as headA1 on a locked open task:
    //   can_edit true, can_cancel false, can_delete false.
    // As staff: can_submit true, can_request_extension false, can_comment true.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter="TaskLocksTest|TaskCommentsAndFilesTest|TaskEditCancelTest"`
Expected: FAIL. `TaskLocks` does not exist, and the comment and edit on a locked task are refused.

- [ ] **Step 3: Implement** `TaskLocks`, the new `LOCKED` text and the split of F7 in each service and in `TaskAbilities::for()`.

- [ ] **Step 4: Run them to see them pass**

Run: the same command. Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run `php artisan test --filter=Tasks` and Pint.

---

### Task 4: The statistics endpoint and its permission

**Files:**
- Modify: `database/seeders/PermissionSeeder.php`:
  - a `'tasks' => ['tasks.statistics.view']` entry, with a comment pointing at spec §9.4;
  - the label «عرض إحصائيات المهام».
- Modify: `app/Modules/Auth/Support/PermissionReach.php`: add `tasks.statistics.view` to `ROW_SCOPED`, with the comment «Task statistics (2026-12-17): the employee query filtered by RequestRowScopes through the employee's current unit (tasks plan F8).»
- Modify: `tests/Feature/Auth/PermissionSeederTest.php`:
  - `TOTAL` goes to 52;
  - the expected list gains `'tasks.statistics.view'` after `'scheduling.view'`;
  - the docblock gains the line «Task statistics added one (2026-12-17): `tasks.statistics.view`.»
- Create: `app/Modules/Tasks/Requests/TaskStatisticsRequest.php`. It uses `App\Modules\Attendance\Requests\Concerns\ReportsOnPeople`:
  - in `prepareForValidation`: `normalisePeople()`, then `expandMonth()`;
  - the rules: `rangeRules()` and `peopleRules()`;
  - `capRange` in `after`;
  - the messages: `sharedMessages()`.
- Create: `app/Modules/Tasks/Services/TaskStatistics.php`
- Create: `app/Modules/Tasks/Controllers/TaskStatisticsController.php` (invokable)
- Modify: `app/Modules/Tasks/routes.php`: `Route::get('/statistics', TaskStatisticsController::class)->middleware('permission:tasks.statistics.view')->name('statistics')`, placed beside `/assignable`.
- Test: `tests/Feature/Tasks/TaskStatisticsTest.php`

**Interfaces:**
- Consumes:
  - `TaskPerformance::summarise`;
  - `RequestRowScopes::forUser(User, 'tasks.statistics.view')->applyTo(...)`;
  - `Employee::withTrashed()->matchingPeople($filters)`;
  - `EmployeeStub::from`.
- Produces: `TaskStatistics::for(User $user, string $from, string $to, array $filters): array`, which is the response's `data`:

```
{ from, to,
  employees: [ { employee: EmployeeStub, department: {id, name} | null,
                 counted, on_time, late, not_done, pending_review, upcoming,
                 cancelled_excluded, returns, extensions_approved,
                 on_time_rate: ?float  (ratio × 100, 1 decimal), applicable: bool } ],
  units:     [ { department: {id, name} | null, employees: int, the same counts, on_time_rate } ],
  totals:      { employees: int, the same counts, on_time_rate } }
```

**The candidate employees** are those in reach who have a task with `due_date` in `[from − MAX_DAYS, to]`, found with a `whereIn` subquery on `tasks.assignee_id`. The page is then filtered by F8 (`counted + upcoming > 0`).

- [ ] **Step 1: Write the failing tests**

```php
public function test_statistics_need_the_permission(): void
{
    // No permission → 403. With actingAsUserWithPermissions(['tasks.statistics.view']) → 200.
}
public function test_statistics_give_counts_and_rates_per_employee_and_unit(): void
{
    // staff: 2 on time, 1 late, 1 not done. staff2: 1 on time. staffB: nothing.
    // The period is March 1–14.
    // employees: [staff, staff2] by name (staffB absent, Q16);
    //   staff's on_time_rate 62.5, applicable true; staff2's applicable false.
    // units: one row, a1: employees 2, counted 5, on_time 3, late 1, not_done 1, on_time_rate 70.0.
    // totals: the same.
}
public function test_statistics_hold_no_task_contents(): void
{
    // A task titled «عنوان سري» with description «وصف سري»: the raw response contains neither.
}
public function test_a_moved_employee_counts_in_their_current_unit_only(): void
{
    // staff's tasks are assigned in a1; then staff moves to b (department_id = b).
    // A unit grant on a → staff is absent. A unit grant on b → staff is present, with every task,
    // and the unit row is b.
}
public function test_a_departed_employee_still_counts(): void
{
    // staff2 is soft-deleted after their tasks → still listed.
}
public function test_the_range_is_required_capped_and_takes_a_month(): void
{
    // Without from: 422 «تاريخ البداية مطلوب.»
    // 2027-01-01..2027-04-05 (95 days): 422 «النطاق الزمني المحدد طويل جداً (الحد الأقصى ٩٢ يوماً).»
    // month=3&year=2027 → data.from '2027-03-01', data.to '2027-03-31'.
}
public function test_filters_narrow_to_a_unit_or_an_employee(): void
{
    // department_id=b → staffB only (when staffB has tasks). employee_id=staff → staff only.
}
```

Add `tasks.statistics.view` to the seeder before running the tests: `actingAsUserWithPermissions` and `actingAsScopedUser` only grant permissions that exist in the catalogue.

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter="TaskStatisticsTest|PermissionSeederTest|PermissionReachTest"`
Expected: FAIL. There is no route (404), and `TOTAL` is 51.

- [ ] **Step 3: Implement** the request, the service, the controller, the route, the seeder entry and the reach entry.

- [ ] **Step 4: Run them to see them pass**

Run: the same command. Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run `php artisan test --filter="Tasks|Permission"` and Pint.

---

### Task 5: The docs and the full run

**Files:**
- `docs/API_DOCUMENTATION.md`:
  - A new **§22.12 «Task statistics — إحصائيات المهام»**, covering:
    - the permission and its reach (F10, Q14);
    - the range and the filters, with every message (F9);
    - the response, with an example;
    - who is listed (Q16) and the units rule (F8);
    - the counting rules (F1–F3, Q15);
    - «no contents».
  - In §22.4 and §22.5, the locked rule (Q13, F7) and the new `LOCKED` text.
  - The quick-reference row `18zzzzy | GET | /api/tasks/statistics | bearer | tasks.statistics.view (§22.12)`.
- `postman/Alraqi-ERP.postman_collection.json`: a «Task statistics» request in the tasks folder, with `from`, `to`, `department_id`. It is inserted textually, and the diff must be additions only, with the JSON still valid.
- The spec `docs/superpowers/specs/2026-12-13-tasks-design.md`:
  - the status line gains «piece 4 built»;
  - §6's «Once `locked_at` is set nothing changes at all» becomes the Q13 rule;
  - §9.1 gains `upcoming` and the Q15 rule;
  - §9.3 gains `locked_due`, F5 and F6;
  - §9.4 gains Q14, Q16 and F8;
  - §15 gains Q13–Q16.
- `docs/EMPLOYEE_APP_V1_WORK_ORDER.md` §8: a dated entry covering:
  - what was built;
  - the deploy: `migrate`, then `db:seed --class=PermissionSeeder`, then give HR's role `tasks.statistics.view` company-wide;
  - what was checked;
  - what was not: the screens (piece 5), and the evaluation calling the lock.
- `docs/START_HERE.md` §10 item 0: one sentence for piece 4. Next comes piece 5 (screens), then the evaluation's design.

- [ ] **Step 1: Write the docs** above.

- [ ] **Step 2: The full run**

Run: `php artisan test > storage/logs/task-performance-suite.log 2>&1; grep -E "FAILED|Tests:" storage/logs/task-performance-suite.log`
Expected: every test passes besides the environment skip. Name any failure in the report (the known flaky `DocumentPrinterTest` cases: rerun them alone).

Run: `vendor/bin/pint --test`
Expected: clean.

Run: `php artisan route:list --path=api/tasks`
Expected: 28 routes (piece 3's 27 and `/statistics`).

Run, only if the local MySQL `raqi_erp` is up: `php artisan migrate`
Expected: `tasks` gains `locked_due`. If MySQL is down, record that it was not checked.

- [ ] **Step 3: Checkpoint.** Commit nothing; the owner commits.
