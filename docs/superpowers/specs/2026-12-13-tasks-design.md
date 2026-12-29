# Tasks — design

> **Status:** approved; **piece 1 built** (2026-12-14, the holiday calendar),
> **piece 2 built** (2026-12-15, the tasks core, branch `tasks-core`; API doc
> §22), **piece 3 built** (2026-12-16, recurring tasks, branch
> `recurring-tasks`; API doc §22.11; its questions Q8–Q12 answered, §15), **piece 4
> built** (2026-12-17, reading for others, branch `task-performance`; API doc
> §22.12; Q13–Q16 answered, §15). Written 2026-12-13 from the closed decision round. Its seven
> questions for the owner (§15) were **answered the same day, every one on its
> recommendation**, and the sections they touch are written to match. The
> owner approved the whole design the same day.
> **The decisions it builds on:** every `الإجابة:` line of
> [`DECISION_ROUND_TASKS.md`](../../DECISION_ROUND_TASKS.md) (T1–T20, closed
> 2026-12-13), referred to here as **T*n***, and the carried items of its §ط;
> and the answers of
> [`DECISION_ROUND_PERFORMANCE.md`](../../DECISION_ROUND_PERFORMANCE.md) that
> concern tasks (P1, P4, P12, P16), referred to as **P*n***. Where this design
> and a round disagree, the round wins and this file is wrong.
> **Why it exists before the evaluation:** P1 — the evaluation's criterion 03
> (30%) is a score proposed from tasks done on time. The evaluation reads this
> module through one service (§9); it is designed after this one.
> **Built as five pieces** (§14), each with its own plan.

---

## 1. Intent

**What it is for.** A manager gives a member of their unit a piece of work with
a due date; the employee does it and submits it; the manager accepts it or sends
it back. The record of what was due, what was done, and when, is the evidence the
performance evaluation reads.

**Who it is for.**

- **Unit managers** at every level, and **المدير العام**, who assign, review and
  follow.
- **Every employee** with an account, who receives tasks in the app.
- **Collaborators** from any unit, who follow a task and comment on it.
- **HR**, who sees counts and ratios only (T16.3), for the evaluation and its
  reports.

### 1.1 Goals

1. One meaning of «منجزة» across the company (T1): a submission the assigner
   accepted (T8).
2. A fair on-time judgement: dated at the submission, not the review (T8); a due
   date on leave, a holiday or a day off moved automatically (T11); a due date
   moved only by an approved extension (T10).
3. A summary per employee and period that the evaluation can turn into a
   proposed score (§9), with the evidence beside it (returns, extensions).
4. Weekly and monthly recurring tasks (T15).
5. The app and the dashboard both (T19), with push notifications (T20).

### 1.2 Non-goals

- **Kanban boards and custom columns** (T1). The dashboard may *show* tasks in
  columns by status; there is no board object.
- **Projects and phases** (T2). Added when a projects module exists.
- **Tasks an employee sets themself** (T7).
- **The score.** Thresholds, the 1–5 mapping and the manager's amendment belong
  to the evaluation (P1, T14.2); this module supplies the counts (§9).
- **Time tracking, subtasks, checklists, dependencies, Gantt.** Not asked for.

### 1.3 Anti-goals

- **No second org-chart walk.** Who manages whom is `ManagementChain` and the
  managed-units reading of `AccessScope`, as everywhere else.
- **No hard delete of evidence.** After the assignee has seen a task it is
  cancelled with a reason, never deleted (T17).
- **No permission that makes someone a manager.** Assigning follows the tree
  (T5), as documents' "every manager creates documents" did.

---

## 2. Constraints

- Laravel module `app/Modules/Tasks`, the conventions of
  [`API_BUILD_STANDARD.md`](../../API_BUILD_STANDARD.md): thin controllers,
  services, form requests, resources, Arabic messages, `audit` middleware.
- **Dates are company dates.** A due date is a date, not a time; "on time" means
  submitted on or before it, by `AttendanceCalendar::timezone()`. `DevClock`
  moves it in local testing, as for attendance.
- **Working days come from Scheduling** (`ScheduleResolver::shiftsFor`), approved
  leave from Leave (`ApprovedLeaveFromRequests::spans`), holidays from the new
  calendar (§10). Tasks reads them; it does not copy them.
- **Files** through `AttachmentStore` and the `attachments` table (morphs), as
  leave and announcements.
- **Notifications** through `SendPushNotification`, every type catalogued in
  `NotificationEventCatalogue` (its test fails otherwise).
- Tests on SQLite `:memory:`; Pint clean.

---

## 3. Concepts

| Term | Meaning |
|---|---|
| **Assigner** (المُسند) | The manager who created the task. Reviews it (T8) and decides extensions (T10) |
| **Assignee** (المنفّذ) | The one employee responsible (T6). The task counts for them only |
| **Collaborator** (متعاون) | An employee from any unit added to follow and comment (T6, §ط.2). Never counted |
| **Due date** | Mandatory (T9). Changes only through an approved extension (T10, T17) |
| **Effective due date** | The due date, or — if that day is not a working day for the assignee (off by schedule, an official holiday, approved leave) — the first working day after it (T11). Computed when read, never stored (§7) |
| **Submission** | The assignee hands the task in, with a note and files. Accepted → the task is done, dated at this submission; returned → back to work, with a reason (T8, T12) |
| **Series** | A recurring task: weekly or monthly, producing one ordinary task per occurrence (T15) |

---

## 4. Who may do what

| Act | Who |
|---|---|
| Create, assign | A **unit manager**, to any employee in their unit's subtree except themself (T5, decision 14); **المدير العام** to anyone. A manager manages one unit only (D27) |
| Add or remove collaborators | The assigner — any active employee, any unit (T6) |
| Edit title, description, priority, attachment requirement | The assigner, before the task is done (T17) |
| Start, submit, request an extension | The assignee |
| Accept, return, decide an extension | The **reviewer**: the assigner while they are an active employee who still manages the assignee (the assignee is in their unit's subtree); **otherwise the assignee's current manager** by `ManagementChain`, notified when the role passes to them (§15 Q2). Resolved when read, never stored |
| Cancel (with a reason) | The assigner, or المدير العام |
| Delete | The assigner, **only before the assignee has opened it** (T17) |
| Comment | Assigner, assignee, collaborators |
| See a task | Its assigner, assignee and collaborators; **every manager above the task's unit** (the unit's subtree managers up the tree, T16.1); المدير العام (T16.2) |
| See counts and ratios only | Holders of `tasks.statistics.view`, through `AccessScope` (HR, T16.3) |

**Managers above** see, and do not act — except المدير العام, who may also
cancel (§ط.4, §15 Q3).

**The task's unit** is the assignee's unit **at assignment**, stored on the task.
An employee who later moves keeps their open tasks with their assigner and that
unit (§15 Q4); if the assigner no longer manages them, review passes to their
current manager (Q2). The evaluation reads by assignee, so the move changes
nothing there.

**No new permission for managers.** Two new permissions, both seeded into no
role (the deploy adds them to HR's role, as with scheduling):
`tasks.statistics.view` (§9.4) and `holidays.manage` (§10).

---

## 5. Data model

### 5.1 `tasks` (morph alias `task`)

| Column | Type | Notes |
|---|---|---|
| `id` | bigint | |
| `title` | string(200) | |
| `description` | text, null | |
| `priority` | tinyint | `TaskPriority`: low 1, normal 2, high 3, urgent 4 (§ط.1). Display only — no weight in the count (T13) |
| `status` | tinyint | `TaskStatus`, §6 |
| `assigned_by` | FK employees | The assigner |
| `assignee_id` | FK employees | |
| `department_id` | FK departments | The assignee's unit at assignment |
| `due_date` | date | Current due date (after approved extensions) |
| `original_due_date` | date | As first set; never changes |
| `requires_attachment` | bool | A submission must carry a file (T18) |
| `series_id` | FK task_series, null | Set on an occurrence (§8) |
| `seen_at` | timestamp, null | First time the assignee opened it — ends the right to delete (T17) |
| `started_at` | timestamp, null | |
| `done_on` | date, null | The accepted submission's date — the one the count reads (T8) |
| `done_at` | timestamp, null | When the reviewer accepted |
| `cancelled_at`, `cancelled_by` (users), `cancellation_reason` | | |
| `locked_at` | timestamp, null | Set by the evaluation when the period is approved (§9.3) |
| timestamps, soft deletes | | Soft delete only for the pre-seen delete |

Indexes: `(assignee_id, due_date)`, `(department_id, status)`, `(assigned_by, status)`.

### 5.2 `task_submissions`

One row per hand-in. Files attach here (morph `task_submission`).

`task_id`, `submitted_by` (employee), `note` text null, `submitted_at`,
`submitted_on` (date, company calendar), `outcome` (null pending / accepted /
returned), `decided_by` (employee) null, `decided_at` null, `return_reason` null.

**At most one pending submission per task.** The count of `returned` rows is the
task's **returns** (T12).

### 5.3 `task_extensions`

`task_id`, `requested_by`, `from_due_date`, `requested_due_date`, `reason`,
`status` (pending / approved / rejected / withdrawn), `decided_by`,
`decided_at`, `decision_note`. **At most one pending per task.** On approval,
`tasks.due_date` becomes `requested_due_date` (T10).

### 5.4 `task_collaborators`

`task_id`, `employee_id`, `added_by`, timestamps; unique `(task_id, employee_id)`.
The assignee and the assigner cannot be collaborators on their own task.

### 5.5 `task_comments`

`task_id`, `author_id` (employee), `body` text, timestamps. Files attach here
(morph `task_comment`) — from any party, collaborators included (§15 Q6).
**Not edited, not deleted** — the thread is part of the record.

### 5.6 `task_events`

The activity log shown in the task (§ط.3): `task_id`, `actor_id` (user, null for
the system), `type` (string: `created`, `assigned`, `seen`, `started`,
`submitted`, `accepted`, `returned`, `extension_requested`,
`extension_approved`, `extension_rejected`, `edited`, `collaborator_added`,
`collaborator_removed`, `cancelled`, `locked`), `data` json, `created_at`. The
request-level audit log still records every call, as elsewhere.

### 5.7 `task_series` (§8)

`title`, `description`, `priority`, `requires_attachment`, `assigned_by`,
`assignee_id`, `department_id`, `collaborator_ids` json, `frequency` (weekly /
monthly), `weekday` (0–6, weekly) or `day_of_month` (1–31, monthly; past the
month's end = its last day), `starts_on`, `ends_on` null, `stopped_at` null,
`stopped_by` null, `stop_reason` null (`assignee_left` or
`assigner_cannot_assign` when the series stopped itself; null when someone
stopped it — this is the "event" of §8's self-stop), `last_generated_due` date
null, timestamps.

### 5.8 Files on the task itself

The assigner's files at creation attach to the task (morph `task`).

---

## 6. A task's life

```
             ┌────────── returned (reason) ──────────┐
             ▼                                       │
  new ──► in_progress ──► submitted ──► accepted = done
   │            │              │
   └────────────┴──────────────┴──► cancelled (reason)
```

`TaskStatus`: **new 1** (جديدة), **in_progress 2** (قيد التنفيذ), **submitted 3**
(بانتظار المراجعة), **done 4** (منجزة), **cancelled 5** (ملغاة) — T1.

- **new → in_progress:** the assignee taps «بدء». Optional: submitting from
  `new` is allowed and passes through `in_progress` in the log.
- **→ submitted:** the assignee submits a note and files. Refused when
  `requires_attachment` and no file is sent. Writes a `task_submissions` row
  dated `submitted_on` = today.
- **submitted → done:** the reviewer accepts. `done_on` = that submission's
  `submitted_on` — **not** today (T8). A slow review never makes a task late.
- **submitted → in_progress:** the reviewer returns it with a reason. The
  submission is marked `returned`; the task's returns count rises (T12).
- **→ cancelled:** with a reason, from any state but done. A pending extension
  is withdrawn. A cancelled task is out of every count (T14).
- **Done is final.** No reopening; work found wanting later is a new task
  (§15 Q7).
- **Locked** (`locked_at`, §9.3): the task keeps the result it had at the lock
  (§15 Q13). The work on an open one goes on — start, submit, accept, return,
  comment, edit, collaborators — but it cannot be cancelled, deleted or
  extended, since each would change a counted result.
- **Delete** (soft): the assigner, only while `seen_at` is null (T17). The
  assignee is notified neither way, since they have not seen it.
- **Editing** (T17): title, description, priority, `requires_attachment` and
  collaborators, until done. The due date only through an extension.

**Extensions (T10).** The assignee requests a new date with a reason while the
task is new or in progress (not while submitted, not after done). The reviewer
approves — the due date moves, `original_due_date` stays — or rejects with a
note. Every extension is shown to the evaluator (§9). The assigner cannot move
the date unasked: an extension is the employee's request (T10's answer, not B).

---

## 7. On time — the effective due date (T11)

When a task is judged, the **effective due date** is computed:

1. Start from `due_date`.
2. While that day is **not a working day for the assignee** — no shift in
   `ScheduleResolver::shiftsFor` for it, **or** an official holiday that applies
   to them (§10), **or** covered by their approved leave
   (`ApprovedLeaveFromRequests::spans`) — move one day forward.
3. Stop after 60 days (a guard against an endless leave); past that, the due date
   stands.

Then: **on time** if `done_on` ≤ effective due date; **late** if done after it.

**Computed when read, never stored:** leave approved after the task was created,
or a holiday added later, must still count — a stored value would be stale. The
task screen shows both: «الموعد: الخميس 2027-01-07 (عطلة رسمية) — يُقبل حتى
الأحد 2027-01-10».

---

## 8. Recurring tasks (T15)

- A manager creates a **series** instead of a task: the same fields, plus
  weekly (a weekday) or monthly (a day of the month), a start and an optional
  end. **Daily is refused** (T15's answer).
- **Occurrences are ordinary tasks** (`series_id` set): same life (§6), same
  review (T15.3), each counted on its own (T14).
- **Generation:** a daily command, `tasks:generate-occurrences`, creates each
  occurrence **ahead of its due date** — a weekly one 6 days ahead, a monthly one
  7 days ahead (§15 Q5) — so the employee sees it in time. It records
  `last_generated_due` and is idempotent (one occurrence per series and due
  date, unique index).
- **Editing a series** changes only occurrences not yet generated, and a
  changed weekday, day or frequency takes effect from the **next period**: no
  second occurrence in the week (Saturday–Friday) or month that already has
  one (§15 Q12). **Stopping**
  it (`stopped_at`) generates nothing further; generated occurrences live on and
  may be cancelled one by one.
- A series whose assignee leaves the company, or whose assigner no longer
  manages them, stops itself, with an event and a notification to the assigner.

---

## 9. What the evaluation reads

### 9.1 `TaskPerformance` (the one entry point)

```php
TaskPerformance::summarise(array $employeeIds, string $from, string $to): array
// per employee:
// counted, on_time, late, not_done, upcoming, cancelled_excluded,
// returns, extensions_approved, pending_review,
// ratio  = (on_time + 0.5 × late) / counted          (T14.1)
// applicable = counted >= 3                           (T4)
```

- **Counted:** every task of the assignee whose **effective due date** falls in
  `[from, to]` — once locked, the date stored at the lock (§9.3) — not
  cancelled, not deleted (T14), **and either done or past that date**. An open
  task whose date has not passed is `upcoming`, not counted yet (§15 Q15); the
  date itself is still a day to do it on.
- **on_time / late:** done, judged by §7 — **at the time of reading**: a task
  due in the period and done after it (before the read) is late, not undone.
  **not_done:** not done when read, past its date. A locked task counts as it
  stood at the lock: done after it is not done (Q13).
- **pending_review:** submitted, not yet decided — a subset of `not_done`,
  reported so the evaluator sees it. The summary is computed fresh on every read,
  so a review that settles before the evaluation is submitted moves the task to
  on time or late (dated at the submission, T8). Locking (§9.3) ends that.
- **Not applicable** below 3 counted tasks — the evaluation then marks
  criterion 03 «غير متاح للتقييم» (T4, P11).
- The thresholds and the 1–5 score are the evaluation's (T14.2).

### 9.2 Evidence for the evaluator

Per employee and period, a list of the counted tasks with title, due and
effective due dates, done date, returns and extensions, so the manager can see
why the proposed score is what it is and amend it with a reason (P1). Returns
are also the evidence for criterion 04, quality (T12).

### 9.3 Locking

The evaluation, when it approves an employee's period, calls
`TaskLocks::lockThrough(employeeId, to)`, setting `locked_at` on every counted
task whose date is on or before `to` (earlier periods included), and
`locked_due`, the date it was counted by, and `locked_outcome`, its result
then: from then on both stand, so leave or a holiday added later never moves
a task out of an approved period, nor changes its result. The employee's
last approved date is kept (`task_lock_marks`): a task left out that later
falls back on or before it (a holiday or an excuse removed) counts the day
after, in the next open period — never in an approved one, never nowhere. A
pending extension is withdrawn, noted in the task's `locked` event — a locked
date cannot move. Until the evaluation exists nothing is locked.

### 9.4 For HR (T16.3)

`GET /api/tasks/statistics` — counts and ratios per unit and per employee for a
period, scoped by `AccessScope` on `tasks.statistics.view`. **No titles, no
descriptions, no comments.** The monthly dashboard of P16 reads the same.
An employee is placed and reached by their **current unit** (Q14); only those
with a task in the period are listed (Q16); a unit's row sums its own members.

---

## 10. The official holiday calendar (P4)

T11 needs holidays, and P4 decided the calendar exists and HR keeps it. It was
planned with the evaluation; **tasks need it first, so it is built here, as
piece 1**.

- `official_holidays`: `name`, `starts_on`, `ends_on`, `created_by`,
  timestamps, soft deletes. HR manages it on the dashboard
  (`holidays.manage`; read by any authenticated user).
- **Per work schedule (§15 Q1.1):** `work_schedules` gains `observes_holidays`
  (bool). The data migration sets it **true for `OFFICE` and every other weekly
  schedule, false for `GUARD` and every other cycle** (the two seeded today);
  HR can change it on the schedule form, and a new schedule takes the same
  default by its kind. A holiday applies to a person on a date when the
  schedule in force for them that day observes holidays.
- **One reader — the schedule resolver (settled in piece 1's plan):** on a
  holiday an observing schedule yields **no expected shift**, after HR's one-off
  change and before the assignment or default schedule, so every reader of
  `ExpectedShifts` — attendance, leave, the shift clock, `/api/me`, and tasks'
  §7 — sees it with no code of its own. `ExpectedShifts::holidaysFor(ids, from,
  to)` names the holidays that took a day, for the reports. Routes:
  `/api/scheduling/holidays`.
- **Attendance and leave read it in this piece (§15 Q1.2):**
  - a holiday on a scheduled day is **not a working day**: the reports show it as
    `Off` (with the holiday's name), never `Absent`; no shift is expected, so no
    check-out reminder and no close;
  - a check-in on such a day is recorded as `outside_schedule`, as on any day
    off;
  - leave charges no holiday to the balance (as it already skips days off), and
    the leave form's day count does the same;
  - adding or removing a holiday after the fact re-derives nothing stored:
    reports derive days when read, and leave already filed keeps the days it
    charged — HR corrects a balance by hand, as for any other change.
  These change built modules, so piece 1 carries its own regression run of the
  attendance and leave suites and of `ATTENDANCE_END_TO_END_TEST_SCENARIOS.md`.

---

## 11. Notifications (T20)

All catalogued in `NotificationEventCatalogue`, `reference_type = task`.

| Type | To | When |
|---|---|---|
| `task.assigned` | assignee | created (an occurrence too) |
| `task.collaborator_added` | collaborator | added |
| `task.submitted` | reviewer | submitted |
| `task.accepted` | assignee | accepted |
| `task.returned` | assignee | returned, with the reason |
| `task.extension_requested` | reviewer | requested |
| `task.extension_decided` | assignee | approved or rejected |
| `task.cancelled` | assignee, collaborators | cancelled |
| `task.commented` | every party but the author | new comment |
| `task.due_tomorrow` | assignee | daily, for effective due dates tomorrow |
| `task.overdue_digest` | assignee | **one** daily message: "N tasks overdue" |
| `task.series_stopped` | assigner | a series stopped itself (§8) |

The two daily ones run from `tasks:daily-reminders` at 08:00 company time,
skipping a person's non-working day.

---

## 12. Screens

### 12.1 The app (`alraqi-erp-app`) — T19

- **مهامي** — the assignee's tasks: tabs by status, overdue first; the task
  screen with its thread, files, events, «بدء», «رفع للمراجعة» (note + files,
  camera included), «طلب تمديد».
- **مشترك فيها** — tasks the person collaborates on (§ط.2).
- **For managers:** **المهام المسندة** — create (and a series), the review queue
  (accept / return), extension requests, cancel; the unit's tasks below them.
- **The way in** — a «المهام» tile in الخدمات on الرئيسية; the tab bar does not
  change (Q21).
- **Home card** — due today, overdue, and what awaits the manager's review
  (§ط.5), from `/api/me/summary`. The review queue itself is in the tasks
  screen, not in «بانتظار قراري» (Q22).
- **Files** — a PDF or an image opens in the app; a Word or Excel file goes to
  the phone's share sheet (Q23).
- **Recurring tasks** — set up, read and stop. Editing one, or its files, is
  the dashboard's (Q24).

### 12.2 The dashboard (`erp-dashboard`) — T19

- The manager's screens of 12.1, with a list view and a by-status column view.
  The column view is **for reading**: a card opens its task, nothing is dragged
  (Q20).
- «مهامي» and «مشترك فيها» for **every employee**, with the task's page and its
  acts, as in the app (Q17).
- **المهام المتكررة** — series: create, edit, stop.
- **إحصائيات المهام** (HR) — counts and ratios per unit and employee, no
  contents (T16.3).
- **العطل الرسمية** (HR) — the calendar (§10).

---

## 13. API outline

Under `/api/tasks` unless noted; every list paginated and filtered by status,
due range, unit, assignee.

| Method | Path | What |
|---|---|---|
| GET | `/tasks` | Tasks the caller may see (§4), with `?view=assigned_by_me|mine|collaborating|unit` |
| POST | `/tasks` | Create (manager) |
| GET | `/tasks/{task}` | One task, with submissions, extensions, collaborators, events; sets `seen_at` for the assignee |
| PATCH | `/tasks/{task}` | Edit (§6) |
| DELETE | `/tasks/{task}` | Delete before seen |
| POST | `/tasks/{task}/start` | |
| POST | `/tasks/{task}/submissions` | Submit (multipart) |
| POST | `/tasks/{task}/submissions/{submission}/accept` | |
| POST | `/tasks/{task}/submissions/{submission}/return` | With `reason` |
| POST | `/tasks/{task}/extensions` | Request |
| POST | `/tasks/{task}/extensions/{extension}/approve` · `/reject` | |
| POST | `/tasks/{task}/cancel` | With `reason` |
| POST · DELETE | `/tasks/{task}/collaborators` | |
| GET · POST | `/tasks/{task}/comments` | Multipart for files |
| GET | `/tasks/{task}/attachments/{attachment}` | Download, scoped |
| GET · POST · PATCH | `/tasks/series` … | Series; `POST /tasks/series/{series}/stop` |
| GET | `/tasks/assignable` | Employees the caller may assign to |
| GET | `/tasks/collaborators/search` | Anyone active, by name or number (managers; Q18) |
| GET | `/tasks/statistics` | §9.4 |
| GET · POST · PATCH · DELETE | `/api/scheduling/holidays` | §10 |

`/api/me/summary` gains a `tasks` card: due today, overdue, awaiting my review.

---

## 14. Pieces and order

| Piece | Content |
|---|---|
| **1 — The holiday calendar** | §10: the calendar, `observes_holidays` per schedule, attendance and leave reading it, the dashboard screen and the schedule form's switch |
| **2 — Tasks, backend core** | §5.1–5.6, §6, §7, §4's rules, attachments, notifications, `/me/summary` card |
| **3 — Recurring** | §5.7, §8, the generation command |
| **4 — Reading for others** | `TaskPerformance`, `TaskLocks`, the statistics endpoint (§9) |
| **5 — Screens** | the dashboard (12.2) and the app (12.1), as their own plans in their repositories |

The evaluation's design follows piece 4 and reads only §9.

---

## 15. Questions for the owner — answered 2026-12-13

The round did not settle these. **Every answer took the recommendation**; the
sections above are written to it.

| Q | Answer |
|---|---|
| Q1.1 | **Per work schedule** — office yes, guards' cycle no (§10) |
| Q1.2 | **Attendance and leave read the calendar in piece 1** (§10) |
| Q2 | **The assignee's current manager** reviews when the assigner cannot (§4) |
| Q3 | **Managers above see only**; المدير العام may cancel (§4) |
| Q4 | **Open tasks stay** with their assigner and unit (§4) |
| Q5 | **Weekly 6 days, monthly 7 days ahead** (§8) |
| Q6 | **Collaborators may attach files** to comments (§5.5) |
| Q7 | **No reopening**; a new task instead (§6) |
| Q8 (2026-12-16) | A **suspended** assignee: their occurrences are **skipped and the series resumes** when they are active again; skipped dates are never made up. Only termination, deletion, or the assigner no longer managing them stops it (§8) |
| Q9 (2026-12-16) | The series' files are **stored once and shown on every occurrence**; the assigner changes them on the series (§8) |
| Q10 (2026-12-16) | **The assignee never changes**; stop the series and set up another (§8) |
| Q11 (2026-12-16) | Occurrences are made at **08:00 company time**, before the reminders (§8, §11) |
| Q12 (2026-12-16) | A schedule edit takes effect **from the next period**: never two occurrences in one week or month (§8) |
| Q13 (2026-12-17) | A task still open when locked: **the work goes on, its result stays as at the lock**; no cancel, delete or extension (§6, §9.3) |
| Q14 (2026-12-17) | The statistics place and reach an employee by their **current unit**, as every HR report (§9.4) |
| Q15 (2026-12-17) | An open task **not yet due is not counted** until its date passes; reported as `upcoming` (§9.1) |
| Q16 (2026-12-17) | The statistics list **only employees with tasks** in the period (§9.4) |
| Q17 (2026-12-15, piece 5) | The dashboard carries **every employee's own tasks** («مهامي», «مشترك فيها»), not the managers' screens alone (§12.2) |
| Q18 (2026-12-15, piece 5) | Collaborators are **found by name or number**, two characters or more, by managers only; the company's people are never listed whole (§13) |
| Q19 (2026-12-15, piece 5) | The lists gain an **open/closed** filter and a **search by title** (§13) |
| Q20 (2026-12-15, piece 5) | The column view is **read-only**: every move has a condition that the task's page asks for (§12.2) |
| Q21 (2026-12-16, piece 5) | The app's tasks open from a **tile in الخدمات** on الرئيسية; the tab bar is unchanged (§12.1) |
| Q22 (2026-12-16, piece 5) | The review queue **stands alone in the tasks screen**, its count on the home card; not in «بانتظار قراري» (§12.1) |
| Q23 (2026-12-16, piece 5) | Word and Excel files open **through the phone's share sheet** (§12.1) |
| Q24 (2026-12-16, piece 5) | The app **creates, reads and stops** a recurring task; editing it stays on the dashboard (§12.1) |

The questions as asked:

**Q1 — Holidays: who and how far.**
1. Does a holiday apply to **everyone**, or only to people on fixed schedules —
   the guards' 72-hour cycle working through it? **Recommended: per work
   schedule** — each schedule says whether holidays apply; the office schedule
   yes, the guards' cycle no.
2. Do attendance (a holiday is not an absence) and leave (a holiday is not
   charged) read the calendar **in piece 1**, or later? **Recommended: in piece
   1** — a holiday that tasks honour and attendance counts as an absence would
   contradict itself.

**Q2 — When the assigner cannot review any more** (left the company, or no longer
manages the assignee): **Recommended:** the assignee's current manager
(`ManagementChain`) becomes the reviewer of the open tasks, notified.

**Q3 — Managers above the task's unit:** see only (**recommended**), or also
accept, return and cancel? المدير العام may cancel either way (§ط.4).

**Q4 — An assignee who moves unit:** open tasks stay with their assigner and
unit (**recommended**), or are cancelled for the new manager to reassign?

**Q5 — When an occurrence appears:** weekly 6 days, monthly 7 days before its due
date (**recommended**), or the day it is due?

**Q6 — Collaborators' files:** may a collaborator attach files to a comment?
**Recommended: yes.**

**Q7 — Reopening a done task:** never; a new task instead (**recommended**).
