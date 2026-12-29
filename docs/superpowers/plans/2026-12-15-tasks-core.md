# Tasks core (piece 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A manager gives a member of their unit a dated task; the employee starts it, asks for more time, and submits it with files; the reviewer accepts it or returns it; everyone on it comments. Every party is notified, and the home screen shows what is due.

**Architecture:** This is a new module, `app/Modules/Tasks`, with six tables.
- **Policy:** who may do what is one service, `TaskPeople`. It reuses Documents' `UnitManagers` and `ManagementChain`, so nothing walks the org chart twice.
- **On time:** whether a task is on time is one service, `TaskCalendar`. It reads `ExpectedShifts` (which already knows holidays, from piece 1) and `ApprovedLeave`, and computes when read, never stored.
- **Actions:** each act is a small service. It checks the role first (403), then the task's state (422), writes the task, its event row and its notification in one transaction, and never trusts the client for dates.

**Tech Stack:** Laravel 12 and PHP 8.3. Tests are PHPUnit on SQLite `:memory:`, and Pint must be clean.

**Spec:** `docs/superpowers/specs/2026-12-13-tasks-design.md`. This piece covers §4, §5.1–5.6, §6, §7, §11 (all but `task.series_stopped`) and §13 (all but series and statistics), and adds the `tasks` card to `/me/summary` (§13 end). Read the spec before each task; where this plan and the spec disagree, the spec wins.

**Branch:** `tasks-core`, cut from `holiday-calendar`. Piece 1 is not on `main` yet, and §7 needs its holidays.

## Global Constraints

- **Module and routes.**
  - The module lives in `app/Modules/Tasks`. Its routes load under `/api/tasks`, with middleware `auth:sanctum` and `audit`.
  - Migrations go in `database/migrations/Tasks/`, one per table.
  - The console command goes in `app/Console/Commands/`.
- **No new permission in this piece.** Assigning follows the org tree (spec §4); `tasks.statistics.view` arrives with piece 4.
- **Dates are company dates.**
  - Today is `AttendanceCalendar::today()` and the zone is `AttendanceCalendar::timezone()`. Never use `now()->toDateString()`.
  - A due date is a date, not a time.
- **Working days.**
  - Working days come from `ExpectedShifts::shiftsFor()`; on a holiday it already gives no shift to people whose schedule observes holidays.
  - Approved leave comes from `ApprovedLeave::spans()`, and holiday names from `ExpectedShifts::holidaysFor()`.
  - Read them; never copy them.
- **Files go through `AttachmentStore::store($file, $model, $user)`** onto the morph `attachments` relation.
  - Allowed types (as announcements): `pdf,jpg,jpeg,png,webp,gif,doc,docx,xls,xlsx,ppt,pptx,txt`.
  - At most 20480 KB a file and 10 files per upload.
  - Message: «المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.»
- **Notifications go through `NotificationService::sendToUsers($userIds, $title, $body, $type, $task)`.**
  - The title is the type's catalogue label.
  - Every type is a `NotificationEventCatalogue` constant, added in the task that first sends it.
- **Refusals.**
  - Every refusal is Arabic and raised as `TaskException` (implements `App\Shared\Exceptions\DomainException`).
  - Status codes: 403 for the wrong person, 422 for the wrong state, 404 for an attachment that is not this task's.
- **Done is final** (spec §6). A task with `locked_at` set refuses every write with «هذه المهمة مقفلة بعد اعتماد تقييم فترتها.» (422).
- **`TaskStatus`:** New 1 «جديدة», InProgress 2 «قيد التنفيذ», Submitted 3 «بانتظار المراجعة», Done 4 «منجزة», Cancelled 5 «ملغاة».
- **`TaskPriority`:** Low 1 «منخفضة», Normal 2 «عادية» (the default), High 3 «عالية», Urgent 4 «عاجلة».
- **No commits.** The owner commits (standing rule). Each task ends with a checkpoint: its tests, Pint, and nothing staged.

## Decisions this plan takes that the spec leaves open

These are recommended and should be confirmed by the owner at plan review. Each is pinned by a test in the task named.

| # | Decision | Task |
|---|---|---|
| D1 | A new task's due date is today or later («لا يمكن أن يكون الموعد قبل اليوم.») | 4 |
| D2 | Assignees and collaborators are employees whose status is نشط and who have an active account. Someone suspended, terminated or without a login cannot receive a task | 2, 4 |
| D3 | Accepting a submission while an extension request is pending is refused («قرّر طلب التمديد المعلّق أولاً.»), so a pending extension is never lost to a fast accept | 6 |
| D4 | When review has passed to the assignee's current manager (spec §4, Q2), that reviewer may comment too and is notified of comments | 8 |
| D5 | The reviewer change of Q2 is noticed by the 08:00 daily command. It writes a `review_passed` event and sends a new type, `task.review_passed`, once per change | 9 |
| D6 | "Overdue" is new or in progress, past the effective due date. A task submitted and awaiting review is never overdue | 3, 9 |
| D7 | `task.due_tomorrow` fires for an effective due date on the person's **next working day**. On Thursday the office is reminded of Saturday's tasks, since Friday sends nothing | 9 |
| D8 | The reviewer's queue is `GET /api/tasks?view=to_review` | 4 |
| D9 | Comments stay open on done and cancelled tasks until the task is locked | 8 |
| D10 | Tasks are not under the model-level audit (`HasAuditLog`). `task_events` is the record (spec §5.6), and the request audit logs every call. The morph aliases still get a label and the `auth.audit.view` gate, as holidays did | 1 |

## Review Focus

These are the conditions most likely to hurt a person if they ship wrong. Each has its test in the task named:

- **The assigner moved or left** (Q2, Q4). The task stays with its unit. Review passes to the assignee's current manager, who can accept; the old assigner gets 403. Test in Task 6: `test_review_passes_to_the_current_manager_when_the_assigner_moved`.
- **A slow review never makes a task late** (T8). If the work was submitted on its due date and accepted a week later, `done_on` is the submission's date and the task is on time. Test in Task 6: `test_a_slow_review_keeps_the_task_on_time`.
- **Leave approved after the task was created.** The effective due date moves when read; nothing stored changes. Test in Task 3: `test_leave_approved_after_creation_still_moves_the_due_date`.
- **Double taps.** A second submit while one is pending, or a second accept of the same submission, is refused with 422. Both lock the task row. Test in Task 6: `test_a_second_submit_or_accept_is_refused`.
- **A manager above can see but not act** (Q3). They read the task and its comments. Accepting, cancelling and commenting get 403, but المدير العام may cancel. Tests in Task 5 (`test_only_the_assigner_or_the_general_manager_cancels`) and Task 8 (`test_a_manager_above_reads_but_does_not_comment`).

---

### Task 1: Schema, enums, models

**Files:**
- Create the six migrations in `database/migrations/Tasks/`:
  - `2026_12_15_100000_create_tasks_table.php`
  - `…100100_create_task_submissions_table.php`
  - `…100200_create_task_extensions_table.php`
  - `…100300_create_task_collaborators_table.php`
  - `…100400_create_task_comments_table.php`
  - `…100500_create_task_events_table.php`
- Create the enums in `app/Modules/Tasks/Enums/`: `TaskStatus.php`, `TaskPriority.php`, `SubmissionOutcome.php`, `ExtensionStatus.php`, `TaskEventType.php`.
- Create the models in `app/Modules/Tasks/Models/`: `Task.php`, `TaskSubmission.php`, `TaskExtension.php`, `TaskCollaborator.php`, `TaskComment.php`, `TaskEvent.php`.
- Create `app/Modules/Tasks/Exceptions/TaskException.php`.
- Modify `app/Providers/AppServiceProvider.php` (morph map), `app/Modules/Auth/Resources/AuditLogDetailResource.php` and `AuditTargetStub.php`.
- Test: `tests/Feature/Tasks/TaskModelTest.php`.

**Interfaces:**
- Produces:
  - The table columns of spec §5.1–5.6, with three differences:
    - `tasks` has no `series_id` (piece 3 adds it with its table).
    - The `task_events` row has `created_at` only.
    - `task_collaborators` is unique on `(task_id, employee_id)`.
  - Foreign keys:
    - `assigned_by`, `assignee_id`, `submitted_by`, `requested_by`, `decided_by`, `employee_id`, `added_by` and `author_id` point to `employees`.
    - `cancelled_by` and `task_events.actor_id` point to `users`.
    - `department_id` points to `departments`.
  - `Task` model:
    - Uses `SoftDeletes`.
    - Casts: `status` → `TaskStatus`, `priority` → `TaskPriority`, `due_date`/`original_due_date`/`done_on` → `date:Y-m-d`, and `requires_attachment` → bool.
    - Relations: `assigner()`, `assignee()`, `department()`, `submissions()` (ordered by id), `extensions()`, `collaborators()` (a `HasMany` of `TaskCollaborator`), `comments()`, `events()` and `attachments()` (morph).
    - `isOpen(): bool` is true for New, InProgress and Submitted.
    - `isLocked(): bool` is `locked_at !== null`.
    - `record(TaskEventType $type, ?User $actor, array $data = []): TaskEvent`.
  - `TaskSubmission`: casts `outcome` → `?SubmissionOutcome` and `submitted_on` → date; has `attachments()`.
  - `TaskExtension`: casts `status` → `ExtensionStatus`.
  - `TaskComment`: has `attachments()`.
  - `TaskEvent`: `const UPDATED_AT = null`; casts `data` → array and `type` → `TaskEventType`.
  - `TaskException::forbidden(string $message): self` gives 403; `new TaskException($message)` gives 422, as `SchedulingException`.
  - Morph aliases `task`, `task_submission` and `task_comment`.
  - `TaskEventType` string cases and their `label()`:

    | Case | Label |
    |---|---|
    | `created` | «أُنشئت المهمة» |
    | `assigned` | «أُسندت المهمة» |
    | `seen` | «اطّلع المنفّذ» |
    | `started` | «بدأ التنفيذ» |
    | `submitted` | «رُفعت للمراجعة» |
    | `accepted` | «اعتُمدت» |
    | `returned` | «أُعيدت» |
    | `extension_requested` | «طُلب تمديد» |
    | `extension_approved` | «وُوفق على التمديد» |
    | `extension_rejected` | «رُفض التمديد» |
    | `edited` | «عُدّلت» |
    | `collaborator_added` | «أُضيف متعاون» |
    | `collaborator_removed` | «أُزيل متعاون» |
    | `cancelled` | «أُلغيت» |
    | `locked` | «قُفلت» |
    | `review_passed` | «انتقلت المراجعة» |

    `assigned` and `locked` are not written in this piece.
  - Labels on the other enums:
    - `SubmissionOutcome`: Accepted 1 «مقبول», Returned 2 «مُعاد». Null means pending.
    - `ExtensionStatus`: Pending 1 «بانتظار القرار», Approved 2 «موافق عليه», Rejected 3 «مرفوض», Withdrawn 4 «مسحوب».

- [ ] **Step 1: Write the failing tests** in `TaskModelTest`:

```php
public function test_a_task_casts_its_dates_and_enums(): void
{
    $task = $this->rawTask(['due_date' => '2027-03-18', 'priority' => 3]);
    $this->assertSame('2027-03-18', $task->due_date->toDateString());
    $this->assertSame(TaskStatus::New, $task->status);
    $this->assertSame('عالية', $task->priority->label());
    $this->assertTrue($task->isOpen());
    $this->assertFalse($task->isLocked());
}

public function test_record_writes_an_event_with_its_actor_and_data(): void
{
    $event = $this->rawTask()->record(TaskEventType::Edited, $user = User::factory()->create(), ['changes' => ['title' => ['أ', 'ب']]]);
    $this->assertSame($user->id, $event->actor_id);
    $this->assertSame(['changes' => ['title' => ['أ', 'ب']]], $event->fresh()->data);
    $this->assertSame('عُدّلت', $event->type->label());
}

public function test_a_collaborator_is_listed_once(): void
{
    $task = $this->rawTask();
    $task->collaborators()->create(['employee_id' => $id = Employee::factory()->create()->id, 'added_by' => $task->assigned_by]);
    $this->expectException(QueryException::class);
    $task->collaborators()->create(['employee_id' => $id, 'added_by' => $task->assigned_by]);
}

public function test_the_task_aliases_are_morph_mapped_labelled_and_gated(): void
{
    foreach (['task', 'task_submission', 'task_comment'] as $alias) {
        $this->assertNotNull(Relation::getMorphedModel($alias));
        $this->assertSame(['auth.audit.view'], AuditLogDetailResource::TYPE_VIEW_PERMISSIONS[$alias]);
    }
}
```

`rawTask(array $overrides = [])` is a private helper in the test.
- It creates a task directly through `Task::create`, with an assigner and an assignee from `Employee::factory()`.
- It uses the assignee's `department_id`, status New, and priority 2 unless overridden.
- `due_date` and `original_due_date` both default to `2027-03-18`.

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskModelTest`
Expected: FAIL. The `Task` class does not exist.

- [ ] **Step 3: Implement the migrations, enums, models, exception and the three maps** as the Interfaces block says.
  - Add the indexes of spec §5.1: `(assignee_id, due_date)`, `(department_id, status)` and `(assigned_by, status)`.
  - Add a `task_id` index on every child table.
  - The labels in `AuditTargetStub`: `task` → «مهمة», `task_submission` → «رفع مهمة», `task_comment` → «تعليق على مهمة».

- [ ] **Step 4: Run them to see them pass, then the guard tests**

Run: `php artisan test --filter="TaskModelTest|MorphMapTest|AuditTargetStubTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run `vendor/bin/pint --test`; expected: clean. Commit nothing.

---

### Task 2: Who may do what — `TaskPeople`

**Files:**
- Create: `app/Modules/Tasks/Services/TaskPeople.php`
- Create: `tests/Feature/Tasks/Concerns/TaskFixtures.php`
- Test: `tests/Feature/Tasks/TaskPeopleTest.php`

**Interfaces:**
- Consumes:
  - `App\Modules\Documents\Services\UnitManagers::unitOf(Employee): ?Department` and `::generalManager(): ?Employee`.
  - `ManagementChain::attachTo(EloquentCollection<Employee>): array<int, ?Employee>`.
  - `Department::subtreeIds(array $rootIds): array<int>`.
- Produces (`TaskPeople`):
  - `unitOf(Employee $manager): ?Department`: the one unit they manage, if any.
  - `isGeneralManager(Employee $employee): bool`.
  - `assignable(Employee $manager): Builder` (of `Employee`). Employees whose `department_id` is in the subtree of the manager's unit, with status `EmployeeStatus::Active` and a `user` that is active, excluding the manager. It matches nothing when they manage no unit.
  - `canAssign(Employee $manager, Employee $assignee): bool`.
  - `canCollaborate(Employee $employee): bool`: status Active and an active account (D2).
  - `reviewersOf(Collection<int, Task> $tasks): array<int, ?Employee>`, keyed by task id. Rule of spec §4:
    - The assigner reviews while they are not trashed, have status Active, and the assignee's **current** `department_id` is in their unit's subtree.
    - Otherwise the assignee's `ManagementChain` manager reviews.
    - Batched: at most one `attachTo` for the whole collection.
  - `reviewerOf(Task $task): ?Employee`.
  - The chain's answer is taken as it is. A terminated manager still named on a unit is that unit's manager until HR vacates the post, as in approvals and documents; this piece does not add a second rule.
  - `visibleTo(User $user): Builder` (of `Task`). Matches tasks where the caller's employee is the assignee, the assigner or a collaborator, or where `department_id` is in their unit's subtree (المدير العام's subtree is the whole tree). A user with no employee sees nothing.
- Produces (`TaskFixtures`, a trait):
  - Seeds `SchedulingSeeder` and sets `Carbon::setTestNow('2027-03-15 09:00:00')` (a Monday) in `setUpTasks()`.
  - Builds the tree `gm` (root, managed by `gm`) → `a` (division, `headA`) → `a1` (section, `headA1`), and `b` (division, `headB`).
  - Staff: `staff` and `staff2` in `a1`, `staffB` in `b`. Every person has an account.
  - Exposes `$this->units[...]` and `$this->people[...]`.
  - Helpers:
    - `person(Department $unit): Employee`
    - `actingAsPerson(Employee): User`
    - `accountOf(Employee): User`
    - `notificationsOf(Employee): array<string>`, the types
    - `task(Employee $assigner, Employee $assignee, array $input = []): Task`, through `TaskCreation` once Task 4 exists. Until then, through `Task::create` with the same defaults as Task 1's `rawTask`.

- [ ] **Step 1: Write the failing tests** in `TaskPeopleTest`. Each asserts ids, with the values below:

```php
public function test_a_unit_manager_assigns_within_the_subtree_only(): void
{
    $ids = $this->people()->assignable($this->people['headA'])->pluck('id')->all();
    $this->assertEqualsCanonicalizing([$this->people['headA1']->id, $this->people['staff']->id, $this->people['staff2']->id], $ids);
    $this->assertFalse($this->people()->canAssign($this->people['headA'], $this->people['staffB']));
}

public function test_the_general_manager_assigns_to_anyone_but_themself(): void
{
    $this->assertTrue($this->people()->canAssign($this->people['gm'], $this->people['staffB']));
    $this->assertFalse($this->people()->canAssign($this->people['gm'], $this->people['gm']));
}

public function test_someone_who_manages_no_unit_assigns_to_nobody(): void
{
    $this->assertSame(0, $this->people()->assignable($this->people['staff'])->count());
}

public function test_suspended_terminated_or_accountless_staff_are_not_assignable(): void
{
    $this->people['staff']->update(['status' => EmployeeStatus::Suspended]);
    $this->accountOf($this->people['staff2'])->update(['is_active' => false]);
    $noLogin = Employee::factory()->create(['department_id' => $this->units['a1']->id]);
    $ids = $this->people()->assignable($this->people['headA'])->pluck('id')->all();
    $this->assertNotContains($this->people['staff']->id, $ids);
    $this->assertNotContains($this->people['staff2']->id, $ids);
    $this->assertNotContains($noLogin->id, $ids);
}

public function test_the_assigner_reviews_while_managing_the_assignee(): void
{
    $task = $this->task($this->people['headA'], $this->people['staff']);
    $this->assertSame($this->people['headA']->id, $this->people()->reviewerOf($task)?->id);
}

public function test_review_passes_when_the_assigner_leaves_or_the_assignee_moves(): void
{
    $task = $this->task($this->people['headA'], $this->people['staff']);
    $this->people['staff']->update(['department_id' => $this->units['b']->id]);
    $this->assertSame($this->people['headB']->id, $this->people()->reviewerOf($task->fresh())?->id);

    $other = $this->task($this->people['headA'], $this->people['staff2']);
    $this->people['headA']->update(['status' => EmployeeStatus::Terminated]);
    $this->assertSame($this->people['headA1']->id, $this->people()->reviewerOf($other->fresh())?->id);
}

public function test_who_sees_a_task(): void
{
    $task = $this->task($this->people['headA1'], $this->people['staff'], ['collaborator_ids' => [$this->people['staffB']->id]]);
    foreach (['staff', 'headA1', 'staffB', 'headA', 'gm'] as $key) {
        $this->assertTrue($this->people()->visibleTo($this->accountOf($this->people[$key]))->whereKey($task->id)->exists(), $key);
    }
    foreach (['staff2', 'headB'] as $key) {
        $this->assertFalse($this->people()->visibleTo($this->accountOf($this->people[$key]))->whereKey($task->id)->exists(), $key);
    }
}

public function test_reviewers_of_a_page_cost_the_same_for_one_task_or_ten(): void
{
    // Count the queries of reviewersOf() over 1 task, then over 10 tasks
    // split between two assigners. Assert the counts are equal.
}
```

In `test_who_sees_a_task`, the `collaborator_ids` input can only be honoured once `TaskCreation` exists. Until Task 4, the fixture's raw path inserts a `TaskCollaborator` row for each id.

In the `staff2` case of `test_review_passes_when_the_assigner_leaves_or_the_assignee_moves`: `headA1` manages `a1`, so `ManagementChain` gives `headA1`.

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskPeopleTest`
Expected: FAIL. `TaskPeople` does not exist.

- [ ] **Step 3: Implement `TaskPeople`** with the signatures above.
  - `visibleTo` is one query: `whereIn` the subtree, or the caller as assignee or assigner, or `whereHas('collaborators')`.
  - The subtree comes from `Department::subtreeIds([$unit->id])`, read once per call.

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter=TaskPeopleTest`
Expected: PASS, 8 tests.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 3: On time — `TaskCalendar` (spec §7)

**Files:**
- Create: `app/Modules/Tasks/Services/TaskCalendar.php`
- Create: `app/Modules/Tasks/Support/EffectiveDue.php`
- Test: `tests/Feature/Tasks/EffectiveDueDateTest.php` (uses `FakesApprovedLeave` from `tests/Feature/Attendance/Concerns`)

**Interfaces:**
- Consumes:
  - `ExpectedShifts::shiftsFor(ids, from, to)`: employee id → date → shift.
  - `ExpectedShifts::holidaysFor(ids, from, to)`.
  - `ApprovedLeave::spans(ids, from, to)` (the contract, so tests can fake it).
- Produces:
  - `final readonly class EffectiveDue(string $date, bool $moved, ?string $reason, ?string $holiday)`. `$reason` is `'holiday'`, `'leave'`, `'day_off'` or null, and names why the **due date** itself is not a working day.
  - `TaskCalendar::MAX_DAYS = 60`.
  - `TaskCalendar::effectiveDues(Collection<int, Task> $tasks): array<int, EffectiveDue>`, keyed by task id.
    - It makes one call to each of the three readers, over `[min due, max due + 60]` for every assignee on the page.
    - It walks forward from `due_date` while the day has no shift or lies in a leave span.
    - When nothing within 60 days is a working day, it returns `EffectiveDue($due, false, null, null)`.
  - `TaskCalendar::effectiveDue(Task $task): EffectiveDue`.
  - `TaskCalendar::workingOn(array $employeeIds, string $date): array<int, bool>`: a shift that day and no leave span.
  - `TaskCalendar::nextWorkingDay(int $employeeId, string $after): ?string`: the first working day strictly after `$after`, within 60 days. Used by Task 9.
  - `TaskCalendar::timeliness(Task $task, EffectiveDue $due, string $today): ?string`:
    - `'on_time'` when done and `done_on` ≤ the effective due date.
    - `'late'` when done after it.
    - `'overdue'` when New or InProgress and today is after the effective due date (D6).
    - Null otherwise, including Submitted and Cancelled.

- [ ] **Step 1: Write the failing tests.** The OFFICE schedule works Saturday to Thursday; Friday is off. Today is 2027-03-15, a Monday.

```php
public function test_a_due_date_on_a_working_day_stands(): void
{
    $due = $this->dueOf('2027-03-16');
    $this->assertSame(['2027-03-16', false, null, null], [$due->date, $due->moved, $due->reason, $due->holiday]);
}

public function test_a_due_date_on_a_friday_moves_to_saturday(): void
{
    $due = $this->dueOf('2027-03-19');
    $this->assertSame(['2027-03-20', true, 'day_off'], [$due->date, $due->moved, $due->reason]);
}

public function test_a_due_date_on_a_holiday_moves_past_it_and_names_it(): void
{
    OfficialHoliday::create(['name' => 'عيد الفطر', 'starts_on' => '2027-03-30', 'ends_on' => '2027-04-01']);
    $due = $this->dueOf('2027-03-30');
    $this->assertSame(['2027-04-03', 'holiday', 'عيد الفطر'], [$due->date, $due->reason, $due->holiday]); // 04-02 is a Friday
}

public function test_a_due_date_in_approved_leave_moves_to_the_first_day_back(): void
{
    $task = $this->taskDue('2027-03-16');
    $this->grantLeave($task->assignee, '2027-03-15', '2027-03-17');
    $due = $this->calendar()->effectiveDue($task);
    $this->assertSame(['2027-03-18', 'leave'], [$due->date, $due->reason]);
}

public function test_leave_approved_after_creation_still_moves_the_due_date(): void
{
    $task = $this->taskDue('2027-03-16');
    $this->assertSame('2027-03-16', $this->calendar()->effectiveDue($task)->date);
    $this->grantLeave($task->assignee, '2027-03-16', '2027-03-16');
    $this->assertSame('2027-03-17', $this->calendar()->effectiveDue($task)->date);
}

public function test_past_sixty_days_the_due_date_stands(): void
{
    $task = $this->taskDue('2027-03-16');
    $this->grantLeave($task->assignee, '2027-03-15', '2027-06-30');
    $due = $this->calendar()->effectiveDue($task);
    $this->assertSame(['2027-03-16', false], [$due->date, $due->moved]);
}

public function test_a_guard_on_a_holiday_keeps_the_due_date(): void
{
    // Assign GUARD from 2027-03-15 with cycle start 2027-03-15.
    // A holiday falls on 2027-03-16, the cycle's second duty day.
    // A task due 2027-03-16 keeps 2027-03-16.
}

public function test_timeliness_reads_done_on_against_the_effective_date(): void
{
    $task = $this->taskDue('2027-03-19'); // moves to Saturday 03-20
    $task->forceFill(['status' => TaskStatus::Done, 'done_on' => '2027-03-20'])->save();
    $this->assertSame('on_time', $this->timeliness($task, '2027-03-25'));
    $task->forceFill(['done_on' => '2027-03-21'])->save();
    $this->assertSame('late', $this->timeliness($task, '2027-03-25'));
    $task->forceFill(['status' => TaskStatus::InProgress, 'done_on' => null])->save();
    $this->assertSame('overdue', $this->timeliness($task, '2027-03-21'));
    $this->assertNull($this->timeliness($task, '2027-03-20'));
    $task->forceFill(['status' => TaskStatus::Submitted])->save();
    $this->assertNull($this->timeliness($task, '2027-03-25'));
}

public function test_a_page_of_dues_costs_the_same_for_one_task_or_ten(): void
{
    // Compare the query count of effectiveDues() for 1 task with that for
    // 10 tasks over 3 assignees. Assert the counts are equal.
}
```

Helpers in the test:
- `dueOf($date)`: `effectiveDue` of a fresh task for an office employee.
- `taskDue($date)`: creates that task.
- `timeliness($task, $today)`.
- `calendar()`.

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=EffectiveDueDateTest`
Expected: FAIL. `TaskCalendar` does not exist.

- [ ] **Step 3: Implement `EffectiveDue` and `TaskCalendar`** with the signatures above.
  - The reason is taken on the due date itself: `holiday` if `holidaysFor` names that date, else `leave` if a span covers it, else `day_off`.

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter=EffectiveDueDateTest`
Expected: PASS, 9 tests.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 4: Create, list, show, assignable, delete before seen

**Files:**
- Create the services in `app/Modules/Tasks/Services/`: `TaskCreation.php`, `TaskNotifier.php`, `TaskAbilities.php`, `TaskQueries.php`.
- Create the requests in `app/Modules/Tasks/Requests/`: `StoreTaskRequest.php`, `TasksIndexRequest.php`, `TaskAttachmentRules.php`.
- Create the resources in `app/Modules/Tasks/Resources/`: `TaskResource.php`, `TaskDetailResource.php`, `TaskSubmissionResource.php`, `TaskExtensionResource.php`, `TaskEventResource.php`.
- Create `app/Modules/Tasks/Controllers/TaskController.php`.
- Create `app/Modules/Tasks/routes.php`.
- Modify `app/Shared/Support/NotificationEventCatalogue.php`:
  - `TASK_ASSIGNED = 'task.assigned'` «أُسندت إليك مهمة»
  - `TASK_COLLABORATOR_ADDED = 'task.collaborator_added'` «أُضفت متعاوناً في مهمة»
- Test: `tests/Feature/Tasks/TaskCreateAndReadTest.php`

**Interfaces:**
- Consumes: `TaskPeople` (Task 2), `TaskCalendar` (Task 3), `AttachmentStore`, `NotificationService`.
- Produces:
  - `TaskCreation::create(User $by, array $input, array $files = []): Task`.
    - `$input` keys: `title`, `description`, `priority`, `assignee_id`, `due_date`, `requires_attachment`, `collaborator_ids`.
    - The assigner is `$by->employee`.
    - If `TaskPeople::canAssign` fails, it throws `TaskException::forbidden('لا يمكنك إسناد مهمة إلى هذا الموظف.')`.
    - It writes: `department_id` = the assignee's current unit, `original_due_date` = `due_date`, status New, the collaborators (each passing `canCollaborate`, never the assignee or the assigner), the files on the task, and a `created` event whose data is `{collaborator_ids}`.
    - Then `TaskNotifier::assigned` and `::collaboratorsAdded`.
  - `TaskNotifier` has one public method per notification. Each maps employees to active user ids and calls `sendToUsers(…, $task)`.
    - The body is the task's title, followed by « — الموعد {due_date}» for `assigned`.
    - Methods: `assigned(Task)` and `collaboratorsAdded(Task, array $employeeIds)`. Later tasks add theirs.
  - `TaskAbilities::for(Task $task, User $user, ?Employee $reviewer): array<string, bool>`. Keys:
    - `can_edit`, `can_delete`, `can_cancel`, `can_manage_collaborators`
    - `can_start`, `can_submit`, `can_request_extension`
    - `can_review`, `can_decide_extension`
    - `can_comment`

    Each key is the role (spec §4) **and** the state (spec §6), plus not locked. Later tasks' services call the same predicates: `isAssigner`, `isAssignee`, `isReviewer`, `isParty` and `isGeneralManager`.
  - `TaskQueries::index(User $user, array $filters): LengthAwarePaginator`.
    - Starts from `TaskPeople::visibleTo`.
    - `view` values:
      - `mine`: assignee
      - `assigned_by_me`
      - `collaborating`
      - `unit`: the subtree of the caller's unit
      - `to_review`: tasks in Submitted, or with a pending extension, whose `reviewersOf` is the caller (D8)
    - Filters: `status`, `due_from`, `due_to`, `department_id` (with its subtree), `assignee_id`.
    - Ordered by `due_date` then `id`; `per_page` is at most 100, default 15.
  - `TaskQueries::toReviewIds(Employee $reviewer): array<int>`.
    - Candidates are Submitted tasks, or tasks with a pending extension, that the reviewer assigned or whose assignee sits in the reviewer's subtree.
    - They are filtered by `reviewersOf`.
    - Task 10 also uses it.
  - `TaskResource` (list row):
    - Fields: `id`, `title`, `priority {value,label}`, `status {value,label}`, `assignee` and `assigner` (`EmployeeStub`), `department {id,name}`, `due_date`, `original_due_date`, `requires_attachment`, `returns_count`, `has_pending_extension`, `created_at`.
    - Also `effective_due {date, moved, reason, holiday}` and `timeliness`, taken from `TaskCalendar::effectiveDues` over the page, which the controller passes in.
  - `TaskDetailResource` adds:
    - `description`, `attachments`, `collaborators` (stubs)
    - `submissions` (`id`, `submitted_by`, `note`, `submitted_at`, `submitted_on`, `outcome {value,label}|null`, `decided_by`, `decided_at`, `return_reason`, `attachments`)
    - `extensions` (`id`, `from_due_date`, `requested_due_date`, `reason`, `status {value,label}`, `decided_by`, `decided_at`, `decision_note`)
    - `events` (`type`, `label`, `actor` name or null, `data`, `created_at`), oldest first
    - `reviewer` (stub), `seen_at`, `started_at`, `done_on`, `done_at`, `cancelled_at`, `cancellation_reason`, `locked_at`, `abilities`
    - Attachment rows have the announcement resource's shape, with a `download_url` of `/api/tasks/{task}/attachments/{id}`.
  - Routes, all `whereNumber`:
    - `GET /` → index
    - `GET /assignable` → the caller's `TaskPeople::assignable`, as stubs with their unit, searchable by `q`, paginated
    - `POST /` → store, «تم إسناد المهمة.»
    - `GET /{task}` → show
    - `DELETE /{task}` → destroy, «تم حذف المهمة.»
  - `show`:
    - A caller who cannot see the task gets 403 «لا يمكنك الاطلاع على هذه المهمة.».
    - When the caller is the assignee and `seen_at` is null, it sets `seen_at` and records `seen`, once.
  - `destroy`:
    - Only the assigner (else 403 «لا تملك صلاحية هذا الإجراء على هذه المهمة.»).
    - Only while `seen_at` is null (else 422 «اطّلع المنفّذ على المهمة؛ لا تُحذف بل تُلغى بسبب.»).
    - It soft-deletes and notifies nobody.
  - `StoreTaskRequest` rules:
    - `title` required, max 200.
    - `description` nullable, max 5000.
    - `priority` is a `TaskPriority` value, default 2.
    - `assignee_id` required, an existing employee.
    - `due_date` required, a date, today or later by `AttendanceCalendar::today()`, with the message «لا يمكن أن يكون الموعد قبل اليوم.» (D1).
    - `requires_attachment` a boolean, default false.
    - `collaborator_ids` an array of distinct employee ids.
    - Plus `TaskAttachmentRules::rules()`. All messages are Arabic.

- [ ] **Step 1: Write the failing tests** in `TaskCreateAndReadTest`. Use the fixture's tree; every HTTP call goes through `actingAsPerson`.

```php
public function test_a_manager_assigns_a_task_with_files_and_collaborators(): void
{
    Storage::fake('local');
    $this->actingAsPerson($this->people['headA1']);
    $response = $this->postJson('/api/tasks', [
        'title' => 'إعداد تقرير الربع', 'assignee_id' => $this->people['staff']->id, 'due_date' => '2027-03-18',
        'collaborator_ids' => [$this->people['staffB']->id], 'attachments' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
    ])->assertCreated()->assertJsonPath('message', 'تم إسناد المهمة.')
      ->assertJsonPath('data.status.value', 1)->assertJsonPath('data.priority.value', 2)
      ->assertJsonPath('data.original_due_date', '2027-03-18')->assertJsonPath('data.department.id', $this->units['a1']->id);
    $task = Task::findOrFail($response->json('data.id'));
    $this->assertCount(1, $task->attachments);
    $this->assertSame(['created'], $task->events->pluck('type.value')->all());
    $this->assertSame(['task.assigned'], $this->notificationsOf($this->people['staff']));
    $this->assertSame(['task.collaborator_added'], $this->notificationsOf($this->people['staffB']));
}

public function test_assigning_outside_the_subtree_or_to_oneself_is_refused(): void
{
    $this->actingAsPerson($this->people['headA1']);
    $this->postJson('/api/tasks', ['title' => 'x', 'assignee_id' => $this->people['staffB']->id, 'due_date' => '2027-03-18'])
        ->assertForbidden()->assertJsonPath('message', 'لا يمكنك إسناد مهمة إلى هذا الموظف.');
    $this->postJson('/api/tasks', ['title' => 'x', 'assignee_id' => $this->people['headA1']->id, 'due_date' => '2027-03-18'])->assertForbidden();
}

public function test_a_due_date_before_today_is_refused(): void
{
    $this->actingAsPerson($this->people['headA1']);
    $this->postJson('/api/tasks', ['title' => 'x', 'assignee_id' => $this->people['staff']->id, 'due_date' => '2027-03-14'])
        ->assertUnprocessable()->assertJsonValidationErrors(['due_date' => 'لا يمكن أن يكون الموعد قبل اليوم.']);
}

public function test_the_assignee_cannot_be_a_collaborator(): void { /* 422 on collaborator_ids, nothing written */ }

public function test_assignable_lists_the_callers_subtree(): void { /* headA1 → staff, staff2; staffB absent */ }

public function test_opening_it_as_the_assignee_marks_it_seen_once(): void
{
    $task = $this->task($this->people['headA1'], $this->people['staff']);
    $this->actingAsPerson($this->people['headA1']);
    $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('data.seen_at', null);
    $this->actingAsPerson($this->people['staff']);
    $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('data.abilities.can_start', true);
    $this->getJson("/api/tasks/{$task->id}");
    $this->assertSame(1, $task->events()->where('type', 'seen')->count());
}

public function test_an_outsider_cannot_open_it(): void { /* staff2 → 403 «لا يمكنك الاطلاع على هذه المهمة.» */ }

public function test_the_views_and_filters(): void
{
    // headA1 assigns t1 to staff, due 03-16. headA assigns t2 to staff2, due 03-17.
    // Assert the ids for each view:
    //   staff mine = [t1]; headA1 assigned_by_me = [t1];
    //   headA unit = [t1, t2]; headA unit&due_from=2027-03-17 = [t2].
    // Submit t1 (raw) → headA1 to_review = [t1].
}

public function test_an_overdue_row_says_so(): void
{
    // A task due 2027-03-16. Move today to 2027-03-18.
    // Assert: mine row timeliness 'overdue', effective_due.date '2027-03-16'.
}

public function test_the_assigner_deletes_only_before_it_is_seen(): void
{
    // Delete before seen → 200, soft-deleted, no notification to staff.
    // Another task: staff opens it, then the delete → 422 with the message.
    // headA (not the assigner) deletes → 403.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskCreateAndReadTest`
Expected: FAIL with 404 (no routes).

- [ ] **Step 3: Implement the services, requests, resources, controller and routes** of the Interfaces block. Then switch `TaskFixtures::task()` to `TaskCreation::create`, keeping its raw defaults for `title`.

- [ ] **Step 4: Run them, and the earlier tasks', to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 5: Edit, collaborators, cancel

**Files:**
- Create: `app/Modules/Tasks/Services/TaskEditing.php`
- Create the requests `app/Modules/Tasks/Requests/UpdateTaskRequest.php`, `CollaboratorsRequest.php` and `ReasonRequest.php` (`reason` required, max 1000, «اكتب السبب.»).
- Create: `app/Modules/Tasks/Controllers/TaskCollaboratorController.php`
- Modify: `TaskController` (`update`, `cancel`), `routes.php`, `TaskNotifier` (`cancelled`)
- Modify the catalogue: `TASK_CANCELLED = 'task.cancelled'` «تم إلغاء المهمة»
- Test: `tests/Feature/Tasks/TaskEditCancelTest.php`

**Interfaces:**
- Consumes: `TaskAbilities` predicates (Task 4), `TaskPeople::canCollaborate`.
- Produces:
  - `TaskEditing::update(Task $task, User $by, array $changes): Task`.
    - Fields: `title`, `description`, `priority`, `requires_attachment`.
    - Only the assigner (403). Refused when done or cancelled (422 «لا تُعدَّل مهمة منجزة أو ملغاة.») or locked.
    - Records `edited` with `{changes: {field: [old, new]}}`, and only for fields that changed. No notification.
  - `TaskEditing::addCollaborators(Task $task, User $by, array $employeeIds): Task`.
    - Errors: «المنفّذ والمُسند لا يُضافان متعاوناً.» and «المتعاون يجب أن يكون موظفاً نشطاً له حساب.» (422, field `employee_ids`).
    - Skips people already on the task.
    - Records `collaborator_added` once per person and notifies only the new ones.
  - `TaskEditing::removeCollaborator(Task $task, User $by, Employee $employee): Task`. Records `collaborator_removed`.
  - `TaskEditing::cancel(Task $task, User $by, string $reason): Task`.
    - The assigner or المدير العام; anyone else gets 403.
    - State: any status but Done or Cancelled (422 «لا يمكن إلغاء المهمة في حالتها الحالية.»), and not locked.
    - Sets `cancelled_at`, `cancelled_by` (the user) and `cancellation_reason`.
    - Withdraws a pending extension (`ExtensionStatus::Withdrawn`).
    - Records `cancelled` with `{reason}`.
    - Calls `TaskNotifier::cancelled`, which sends to the assignee and the collaborators, with the reason in the body.
  - `UpdateTaskRequest` has `due_date` as `prohibited`, with the message «يتغير الموعد بطلب تمديد فقط.».
  - Routes:
    - `PATCH /{task}` «تم تعديل المهمة.»
    - `POST /{task}/cancel` «تم إلغاء المهمة.»
    - `POST /{task}/collaborators` (`employee_ids`) and `DELETE /{task}/collaborators/{employee}`, both «تم تحديث المتعاونين.» and both returning `TaskDetailResource`.
  - Every write runs in `DB::transaction` with the task `lockForUpdate`'d, then re-checks the state.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_assigner_edits_and_the_change_is_logged(): void
{
    // PATCH title + priority 4 → 200.
    // The event data is ['changes' => ['title' => [old, new], 'priority' => [2, 4]]].
}

public function test_the_due_date_moves_only_by_an_extension(): void
{
    // PATCH due_date → 422 due_date «يتغير الموعد بطلب تمديد فقط.»
}

public function test_a_done_or_cancelled_or_locked_task_is_not_edited(): void
{
    // Done → 422 «لا تُعدَّل مهمة منجزة أو ملغاة.»
    // locked_at set → 422 «هذه المهمة مقفلة بعد اعتماد تقييم فترتها.»
}

public function test_the_assignee_cannot_edit(): void { /* 403 */ }

public function test_collaborators_are_added_and_removed(): void
{
    // Add staffB → notified once. Add staffB again → no second row, no
    // second notification. Add staff (the assignee) → 422. Remove staffB →
    // gone, event collaborator_removed.
}

public function test_only_the_assigner_or_the_general_manager_cancels(): void
{
    // headA (manager above, not GM) → 403.
    // gm → 200; status 5; cancelled_by = gm's user id; reason stored.
    // Notifications: assignee and collaborators get task.cancelled.
    // Assert the reason text appears in the notification body.
}

public function test_cancelling_withdraws_a_pending_extension(): void { /* extension row status 4 */ }

public function test_a_done_task_cannot_be_cancelled_and_a_reason_is_required(): void { /* 422 each */ }
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskEditCancelTest`
Expected: FAIL with 404 or 405.

- [ ] **Step 3: Implement `TaskEditing`, the requests, the routes and the notifier method.**

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 6: The work — start, submit, accept, return

**Files:**
- Create: `app/Modules/Tasks/Services/TaskWork.php`
- Create the requests `app/Modules/Tasks/Requests/SubmitTaskRequest.php` (`note` nullable, max 5000, plus the attachment rules) and `ReturnTaskRequest.php` (`reason` required, max 1000).
- Create: `app/Modules/Tasks/Controllers/TaskSubmissionController.php`
- Modify: `TaskController` (`start`), `routes.php`, `TaskNotifier` (`submitted`, `accepted`, `returned`)
- Modify the catalogue:
  - `TASK_SUBMITTED` «مهمة بانتظار مراجعتك»
  - `TASK_ACCEPTED` «تم اعتماد المهمة»
  - `TASK_RETURNED` «أُعيدت إليك المهمة»
- Test: `tests/Feature/Tasks/TaskWorkTest.php`

**Interfaces:**
- Consumes: `TaskPeople::reviewerOf`, `TaskAbilities`, `AttendanceCalendar::today()`.
- Produces:
  - `TaskWork::start(Task $task, User $by): Task`.
    - Only the assignee; only from New (422 «لا يمكن بدء المهمة في حالتها الحالية.»).
    - Sets `started_at` and records `started`.
  - `TaskWork::submit(Task $task, User $by, ?string $note, array $files): TaskSubmission`.
    - Only the assignee; only from New or InProgress (422 «لا يمكن رفع المهمة في حالتها الحالية.»).
    - If `requires_attachment` and there are no files: 422 on `attachments`, «هذه المهمة تتطلب إرفاق ملف عند الرفع.»
    - From New it records `started` first.
    - Creates the submission with `submitted_on` = today, files on the submission, status Submitted, and the event `submitted` with `{submission_id}`.
    - Notifies the reviewer (`reviewerOf`).
  - `TaskWork::accept(Task $task, TaskSubmission $submission, User $by): Task`.
    - Only the reviewer (403).
    - Errors:
      - The submission has already been decided, or is not this task's latest: 422 «تم البت في هذا الرفع من قبل.»
      - A pending extension: 422 «قرّر طلب التمديد المعلّق أولاً.» (D3)
    - Sets outcome Accepted, `decided_by`, `decided_at`, the task to Done, `done_on` = `submission.submitted_on` and `done_at` = now.
    - Records `accepted` and notifies the assignee.
  - `TaskWork::return(Task $task, TaskSubmission $submission, User $by, string $reason): Task`.
    - Same guards as accept.
    - Sets outcome Returned and `return_reason`, puts the task back to InProgress, records `returned` with `{reason}`, and notifies the assignee with the reason.
  - Every method runs in a transaction with the task `lockForUpdate`'d and re-checks the state after the lock.
  - Routes:
    - `POST /{task}/start` «بدأ العمل على المهمة.»
    - `POST /{task}/submissions` «تم رفع المهمة للمراجعة.»
    - `POST /{task}/submissions/{submission}/accept` «تم اعتماد المهمة.»
    - `POST /{task}/submissions/{submission}/return` «تمت إعادة المهمة.»
    - `{submission}` is `scopeBindings()` to the task. All return `TaskDetailResource`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_assignee_starts_then_submits_and_the_reviewer_is_told(): void
{
    // start → status 2, event started.
    // submit with note → status 3, submission submitted_on '2027-03-15'.
    // headA1 receives task.submitted.
}

public function test_submitting_from_new_passes_through_in_progress(): void
{
    // Event types are [created, seen?, started, submitted].
    // Assert started precedes submitted.
}

public function test_a_required_file_is_enforced(): void { /* requires_attachment → 422 attachments, nothing written */ }

public function test_a_slow_review_keeps_the_task_on_time(): void
{
    // Due 2027-03-16. Submit on 03-16 (setTestNow). Accept on 03-23.
    // Assert done_on '2027-03-16' and the show's timeliness 'on_time'.
}

public function test_returning_counts_and_reopens(): void
{
    // Return with reason → status 2, returns_count 1, task.returned to staff
    // with the reason. Submitting again works.
}

public function test_review_passes_to_the_current_manager_when_the_assigner_moved(): void
{
    // headA1 assigns to staff. staff moves to unit b. staff submits.
    // task.submitted goes to headB.
    // headA1 accepts → 403. headB accepts → 200. The task stays in unit a1.
}

public function test_a_second_submit_or_accept_is_refused(): void
{
    // Submit twice → the second gets 422 «لا يمكن رفع المهمة في حالتها الحالية.»
    // Accept twice → the second gets 422 «تم البت في هذا الرفع من قبل.»
}

public function test_accepting_waits_for_a_pending_extension(): void
{
    // Insert a pending TaskExtension row directly; Task 7 builds the endpoint.
    // Accept → 422 «قرّر طلب التمديد المعلّق أولاً.»
}

public function test_only_the_assignee_works_and_only_the_reviewer_decides(): void
{
    // headA1 starts → 403. staff accepts → 403. headA (above) accepts → 403.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskWorkTest`
Expected: FAIL with 404.

- [ ] **Step 3: Implement `TaskWork`, the requests, the controller, the routes and the notifier methods.**

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 7: Extensions (spec §6, T10)

**Files:**
- Create: `app/Modules/Tasks/Services/TaskExtensions.php`
- Create the requests `app/Modules/Tasks/Requests/RequestExtensionRequest.php` (`requested_due_date` required, a date; `reason` required, max 1000) and `DecideExtensionRequest.php` (`note` nullable, max 1000).
- Create: `app/Modules/Tasks/Controllers/TaskExtensionController.php`
- Modify: `routes.php`, `TaskNotifier` (`extensionRequested`, `extensionDecided`)
- Modify the catalogue:
  - `TASK_EXTENSION_REQUESTED` «طلب تمديد موعد مهمة»
  - `TASK_EXTENSION_DECIDED` «تم البت في طلب التمديد»
- Test: `tests/Feature/Tasks/TaskExtensionTest.php`

**Interfaces:**
- Produces:
  - `TaskExtensions::request(Task $task, User $by, string $date, string $reason): TaskExtension`.
    - Only the assignee.
    - Errors:
      - Not New or InProgress: 422 «لا يُطلب التمديد إلا لمهمة جديدة أو قيد التنفيذ.»
      - Another pending: 422 «يوجد طلب تمديد بانتظار القرار.»
      - The date not after the current `due_date`: 422 on `requested_due_date`, «الموعد المطلوب يجب أن يكون بعد الموعد الحالي.»
    - Records `extension_requested` with `{extension_id, from, to}` and notifies the reviewer.
  - `TaskExtensions::approve(Task $task, TaskExtension $extension, User $by, ?string $note): Task`.
    - Only the reviewer. An extension already decided gets 422 «تم البت في طلب التمديد من قبل.».
    - Sets `due_date` to the requested date and leaves `original_due_date` as it is.
    - Records `extension_approved` and notifies the assignee.
  - `TaskExtensions::reject(...)` has the same shape: the status becomes Rejected, `due_date` is unchanged, and it records `extension_rejected`.
  - Routes:
    - `POST /{task}/extensions` «تم إرسال طلب التمديد.»
    - `POST /{task}/extensions/{extension}/approve` «تمت الموافقة على التمديد.»
    - `POST /{task}/extensions/{extension}/reject` «تم رفض التمديد.»
    - All are scoped bindings and return `TaskDetailResource`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_assignee_requests_and_the_reviewer_is_told(): void { /* 201-ish 200; extension pending; headA1 gets task.extension_requested */ }
public function test_approval_moves_the_due_date_and_keeps_the_original(): void
{
    // Due 03-16, request 03-25, approve.
    // Assert due_date '2027-03-25', original_due_date '2027-03-16', task.extension_decided to staff.
}
public function test_rejection_keeps_the_date(): void { /* note stored, due unchanged */ }
public function test_one_pending_at_a_time_and_only_while_open(): void { /* second → 422; after submit → 422 */ }
public function test_the_new_date_must_be_later(): void { /* requested 03-16 when due 03-16 → 422 requested_due_date */ }
public function test_only_the_reviewer_decides(): void { /* staff approves → 403; headA approves → 403 */ }
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskExtensionTest`
Expected: FAIL with 404.

- [ ] **Step 3: Implement it.**

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS, including Task 6's `test_accepting_waits_for_a_pending_extension`.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 8: Comments and file downloads

**Files:**
- Create: `app/Modules/Tasks/Services/TaskComments.php`
- Create: `app/Modules/Tasks/Requests/CommentRequest.php` (`body` required, max 5000, «اكتب التعليق.», plus the attachment rules)
- Create: `app/Modules/Tasks/Resources/TaskCommentResource.php`
- Create: `app/Modules/Tasks/Controllers/TaskCommentController.php`
- Create: `app/Modules/Tasks/Controllers/TaskAttachmentController.php`
- Modify: `routes.php`, `TaskNotifier` (`commented`)
- Modify the catalogue: `TASK_COMMENTED` «تعليق جديد على مهمة»
- Test: `tests/Feature/Tasks/TaskCommentsAndFilesTest.php`

**Interfaces:**
- Produces:
  - `TaskComments::post(Task $task, User $by, string $body, array $files): TaskComment`.
    - Allowed: a party (the assigner, the assignee, a collaborator, or the reviewer; D4), else 403.
    - Refused when locked. Allowed on done and cancelled tasks (D9).
    - Files go on the comment.
    - Notifies every party but the author, with the body cut to 100 characters.
  - `GET /{task}/comments`: anyone who sees the task; oldest first; paginated, `per_page` ≤ 100.
  - `POST /{task}/comments` «تمت إضافة التعليق.» returns a `TaskCommentResource`: `id`, `author` stub, `body`, `attachments`, `created_at`.
  - `GET /{task}/attachments/{attachment}`.
    - Allowed to anyone who sees the task.
    - The attachment must belong to the task, one of its submissions or one of its comments; otherwise 404.
    - A trashed attachment gets 404. The file is streamed through `AttachmentStore::stream`.
  - The `TaskComment` list is never edited or deleted, so there are no routes for either.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_parties_comment_with_files_and_the_others_are_told(): void
{
    // staffB (collaborator) comments with a file.
    // headA1 and staff get task.commented; staffB does not.
}
public function test_a_manager_above_reads_but_does_not_comment(): void { /* headA GET 200, POST 403 */ }
public function test_the_passed_reviewer_comments(): void { /* staff moved to b → headB may comment and is notified of staff's comment */ }
public function test_a_locked_task_takes_no_comment(): void { /* 422 locked message */ }
public function test_files_download_for_viewers_only(): void
{
    // The task file, a submission file and a comment file → 200 for headA.
    // staff2 → 403.
    // An attachment of another task under this task's URL → 404.
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskCommentsAndFilesTest`
Expected: FAIL with 404.

- [ ] **Step 3: Implement it.**

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 9: The daily reminders (spec §11, D5–D7)

**Files:**
- Create: `app/Modules/Tasks/Services/TaskReminders.php`
- Create: `app/Console/Commands/SendTaskReminders.php` (`tasks:daily-reminders`)
- Modify: `routes/console.php`, `TaskNotifier` (`dueTomorrow`, `overdueDigest`, `reviewPassed`)
- Modify the catalogue:
  - `TASK_DUE_TOMORROW` «موعد مهمة غداً»
  - `TASK_OVERDUE_DIGEST` «مهام متأخرة»
  - `TASK_REVIEW_PASSED` «انتقلت إليك مراجعة مهمة»
- Test: `tests/Feature/Tasks/TaskRemindersTest.php`

**Interfaces:**
- Consumes: `TaskCalendar::effectiveDues`, `::workingOn`, `::nextWorkingDay`; `TaskPeople::reviewersOf`.
- Produces `TaskReminders::run(string $today): array{due_tomorrow: int, overdue: int, review_passed: int}`, the counts of notifications sent. It does three things:
  1. **Working assignees.** Take the assignees of open New or InProgress tasks with `due_date` ≤ today + 60 days. Keep only those for whom `workingOn` is true today.
  2. **Per working assignee:**
     - One `task.due_tomorrow` per task whose effective due date equals `nextWorkingDay(assignee, today)` (D7). The body is the title.
     - One `task.overdue_digest` when N > 0 tasks are overdue (D6). The body is «لديك {N} مهام متأخرة.» and the reference is null.
  3. **Reviewer changes.** For every open task (New, InProgress or Submitted), compare `reviewersOf` with the last reviewer known. That is the `reviewer_id` of the latest `review_passed` event, else `assigned_by`.
     - When they differ and the new reviewer is not null: record `review_passed` with `{from_id, reviewer_id}` (actor null) and send `task.review_passed` to the new reviewer.
     - This step runs whatever day it is.

  The command calls `run(AttendanceCalendar::today())` and prints the three counts. It is scheduled with `Schedule::command('tasks:daily-reminders')->timezone($attendance->timezone())->dailyAt('08:00')`.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_due_on_the_next_working_day_is_reminded_once(): void
{
    // Today Thursday 2027-03-18. One task due Saturday 03-20, one due 03-22.
    // run → due_tomorrow 1 for the Saturday task.
}
public function test_one_digest_counts_the_overdue_tasks(): void
{
    // Two tasks due 03-16 and in progress, one submitted due 03-16. Today 03-18.
    // Expect one task.overdue_digest with body «لديك 2 مهام متأخرة.»
}
public function test_nothing_is_sent_on_the_persons_day_off(): void { /* Friday 03-19 → counts 0, 0 */ }
public function test_review_passing_is_told_once(): void
{
    // headA1 assigns to staff. headA1 leaves: soft-delete the employee.
    // A terminated status alone keeps the post in ManagementChain, which
    // would give headA1 back. run twice.
    // headA (the ManagementChain manager of a1 once its head has left) gets
    // exactly one task.review_passed. One review_passed event exists.
}
public function test_the_command_is_scheduled_at_eight_company_time(): void
{
    // Find the 'tasks:daily-reminders' event in app(Schedule::class)->events().
    // Assert expression '0 8 * * *' and timezone config('attendance.timezone')
    // (or AttendanceCalendar::timezone()).
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter=TaskRemindersTest`
Expected: FAIL. `TaskReminders` does not exist.

- [ ] **Step 3: Implement the service, the command, the schedule line and the notifier methods.**

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="Tasks|NotificationEventCatalogueTest"`
Expected: PASS.

- [ ] **Step 5: Checkpoint.** Run Pint.

---

### Task 10: The home card, the docs, the full run

**Files:**
- Modify: `app/Modules/Me/Services/MySummary.php`
- Modify the test `tests/Feature/Me/MySummaryTest.php`: its key list at line 85 gains `'tasks'` after `'leave_requests'`.
- Create: `tests/Feature/Tasks/MySummaryTasksCardTest.php`
- Docs:
  - `docs/API_DOCUMENTATION.md`: a new **§22 «Tasks — المهام»** and a line in §17 for the card.
  - `postman/Alraqi-ERP.postman_collection.json`: a «Tasks» folder, inserted textually as in piece 1, not re-serialised.
  - `docs/EMPLOYEE_APP_V1_WORK_ORDER.md` §8: a dated entry.
  - `docs/START_HERE.md` §10 item 0.
  - The spec's status line: «approved; piece 1 built, piece 2 built».

**Interfaces:**
- Consumes: `TaskCalendar::effectiveDues`, `TaskQueries::toReviewIds`.
- Produces: `/api/me/summary` → `data.tasks = {due_today: int, overdue: int, awaiting_my_review: int}`.
  - `due_today` counts the caller's New or InProgress tasks whose effective due date is today.
  - `overdue` counts those past it.
  - `awaiting_my_review` is `count(toReviewIds(me))`.
  - The card is never null; a person with no tasks gets zeros.

- [ ] **Step 1: Write the failing tests:**

```php
public function test_the_card_counts_due_today_overdue_and_awaiting_review(): void
{
    // staff: one task due today (03-15), one due 03-12 created raw, in progress.
    // headA1: one submitted task to review.
    // staff → {due_today: 1, overdue: 1, awaiting_my_review: 0}
    // headA1 → {0, 0, 1}
}
public function test_a_person_without_tasks_reads_zeros(): void { /* staffB → all 0 */ }
```

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter="MySummaryTasksCardTest|MySummaryTest"`
Expected: FAIL, because `data.tasks` is missing.

- [ ] **Step 3: Add the card to `MySummary`** after `leave_requests`, and update the key list in `MySummaryTest`.

- [ ] **Step 4: Run them to see them pass**

Run: `php artisan test --filter="MySummaryTasksCardTest|MySummaryTest"`
Expected: PASS.

- [ ] **Step 5: Write the docs** listed above.
  - §22 holds:
    - Who may do what (spec §4).
    - The status table.
    - Every route with its request, response example, success message and refusals, word for word from the services.
    - The effective due date and `timeliness`.
    - The notification types.
    - The daily command.
    - Decisions D1–D10.
  - The work order entry covers:
    - What was built.
    - Deploy: `migrate`, the scheduler already running, no seeder.
    - What was checked.
    - What was not: the app and dashboard screens, which are piece 5.

- [ ] **Step 6: The full run**

Run: `php artisan test > storage/logs/tasks-core-suite.log; tail -5 storage/logs/tasks-core-suite.log`
Expected: every test passes, besides the environment skip. Name any failure in the report.

Run: `vendor/bin/pint --test`
Expected: clean.

Run: `php artisan migrate` on the local MySQL `raqi_erp`
Expected: the six tables are created.

Run: `php artisan route:list --path=api/tasks`
Expected: the routes of Tasks 4–8.

- [ ] **Step 7: Checkpoint.** Commit nothing; the owner commits.
