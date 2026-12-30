# End of service, part 1 — ending, backend — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR records that someone is leaving, المدير العام approves it, and the system ends the service after the last day: unit handed over, open work written down, account closed.

**Architecture:** One new table, `employee_separations`. `EmployeeSeparations` records, cancels and corrects; the approval runs on the existing engine; `SeparationOutcome` is the only place one becomes approved, refused or cancelled, `SeparationClosing` the only place a service ends. `HandoverList` works out what is open, live until closing and fixed after. Two commands: one hourly that closes, one each morning that reminds.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-31-end-of-service-design.md` (approved 2026-12-31): §4 to §9, §11, §12 and step 1 of §13. Not §10 (part 2) nor the screens (part 3). Base: `origin/main` at `a4e2fc6`; work on a new local branch `end-of-service`.

**Commits:** the owner decides them. No task commits; each ends with its tests green and Pint clean.

## Global Constraints

- "Nobody's service is ended without المدير العام, except for a death or a transfer" (§1.1), or when المدير العام records it themself (§4.3).
- "One open record per person: a second is refused (**409**)." Open is بانتظار الاعتماد or معتمد. (§4.1)
- "If the last day passes with no decision, they stay employed and keep their access." (§4.2)
- Closing is "all of it or none"; "one that fails does not stop the others". (§6)
- "It warns and never stops": no line of the handover list refuses anything; the unit alone does. (§5, §7)
- "**Nobody records, cancels or reads their own,** the administrator included." (§9) "The employee is told nothing by the system, and the last day is left out of what the server sends them about themself." (§8)
- The direct manager is told "the name and last day, **not the reason**". (§8)
- Days are company dates: `AttendanceCalendar::today()`. The last day is a working day; the service is over from the next.
- Reasons: استقالة 1، إنهاء من الشركة 2، انتهاء عقد 3، نقل إلى شركة شقيقة 4 (asks the company)، تقاعد 5، وفاة 6، أخرى 7 (asks an explanation). States: بانتظار الاعتماد 1، معتمد 2، مغلق 3، مرفوض 4، ملغى 5.
- Permission `hr.separations.manage`, «إدارة إنهاء الخدمة», row-scoped, given to no role.
- Lock order: the approval, then the employee. Nullable timestamps only, but the framework's own.
- `API_BUILD_STANDARD.md`: thin controllers with `ApiRespond`, services, form requests, resources, Arabic messages, `audit` middleware, a key left out means "you may not see this", fixed query counts on lists, Pint clean.
- Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` or `schema:dump`; the owner's `raqi_erp` is not touched. Never open or repeat the values of the Postman collection's variables.

## Decisions this plan makes (S1–S14)

Those marked ★ add to the design or settle something it left open; the owner should know them.

- **S1 ★ — Any holder may cancel a request still waiting,** not only one already approved. The design leaves withdrawal to whoever recorded it; if that person has left, nobody could free the employee from a stuck request. The recorder can still withdraw through the approvals. *Cost if wrong:* one HR holder can take back another's request, with a reason and their name on it.
- **S2 ★ — The direct manager is told of a cancellation too,** since they were told of the approval and may be handing the work over.
- **S3 ★ — One more endpoint, `GET /api/hr/employees/{employee}/separations`:** the person's records, and what the form needs before anything is sent (§13): the reasons, the unit they manage, the handover list.
- **S4 ★ — The refusal must carry a reason** (§4.2 «refused, with a reason»). The engine leaves the note optional; for this subject an empty one is **422** on `note`. The app already asks for it.
- **S5 — If المدير العام changes while a request waits,** the old one's approval is refused: «تغيّر المدير العام. يُسحب هذا الطلب ويُسجَّل من جديد.» Otherwise someone who is no longer المدير العام would end a service.
- **S6 — A late approval closes after it commits,** not inside it. A failure in closing then leaves the approval standing, and the hourly command tries again.
- **S7 — `termination_date` is written at approval past the audit trail;** the record's own audit row holds it. Written normally, an HR employee could read their own last day in the log of their employee row.
- **S8 — Rows about one's own service are left out of the audit log, the approvals list and the approval endpoints** for the person they concern, the administrator included. A line saying that a request was made to an address is not hidden; it holds neither the last day nor the reason.
- **S9 — Refusing to make a leaver a manager gives no reason:** «لا يمكن تعيين هذا الموظف مديراً لوحدة الآن. راجع الموارد البشرية.» Whoever edits units need not know that someone is leaving.
- **S10 — The night shift** is the duty that begins on the last day and ends on a later one: closing waits for its check-out, or for the hour its attendance closes. It waits for the duty, not only for an open check-in, so someone who has not yet checked in at midnight is not locked out.
- **S11 — A current posting that began after the last day** (a late approval) ends on the day it began: the posting's own rule refuses an end before its start, and closing may not fail on it.
- **S12 — A last day left on someone still employed,** from the old form, may be cleared with `termination_date: null` while they have no approved record. No other value of it is accepted.
- **S13 — Someone منتهي الخدمة with no record is completed through the same `POST`.** It makes a closed record, writes the last day and ends the posting. If they still manage a unit the choice is asked, and it takes effect at once.
- **S14 — A leave closed by the system carries no «cancelled by»,** and its steps say «أُغلقت بانتهاء خدمة مقدِّم الطلب».

## Review Focus

- **The person concerned works in HR** and looks for themself in the employee record, their own calendar, the page, the approvals and the audit log. Expected: neither the last day nor the reason, nowhere. Task 9 `test_nothing_tells_the_person_themself`.
- **Two things at once:** المدير العام approves while HR cancels; two closing runs meet. Expected: one wins, the other is told, nothing happens twice. Task 3 `test_a_cancelled_request_cannot_be_approved`, Task 6 `test_closing_twice_does_it_once`, and Task 11 on MySQL with two connections.
- **A manager and their named successor both leave,** or the successor is given another unit first. Expected: the service is closed, the post empty, HR told. Task 6 `test_a_successor_who_cannot_take_it`.
- **A transfer, or an edit of the employee, dated after the last day,** before a late approval. Expected: it closes all the same, and no new posting opens later. Task 6 `test_a_posting_after_the_last_day`, `test_editing_a_leaver_opens_no_posting`.
- **The scheduler was off for days,** or notice is shorter than a week. Expected: every service due is closed at the next run, each reminder goes at most once, and none for a moment already past at approval. Task 8 `test_reminders_by_notice`, Task 6 `test_a_missed_run_is_made_up`.

## File structure

| File (`app/Modules/HR/…` unless said) | Responsibility |
|---|---|
| `Enums/SeparationReason.php`, `SeparationStatus.php` | the reasons and what each asks; the states |
| `Models/EmployeeSeparation.php` | the row; the approval's subject |
| `Support/SeparationDetails.php` | what is said of a leaving |
| `Exceptions/SeparationException.php` | 422, 403, 404, 409, as `ContractException` |
| `Services/EmployeeSeparations.php` | record, complete, change the unit's choice, correct, cancel; who manages whose |
| `Services/SeparationOutcome.php` | approved, refused, cancelled |
| `Services/UnitSuccession.php` | the unit someone manages; who may take it; handing it over |
| `Services/HandoverList.php` | what is still open, for one or many |
| `Services/SeparationClosing.php` | who is due; ending one service |
| `Services/SeparationReminders.php`, `SeparationNotifier.php` | the morning; the messages |
| `Services/SeparationPage.php` | the page's rows and counts |
| `Support/SeparationPrivacy.php` | what is kept from the person concerned |
| `Controllers/SeparationController.php`, `EmployeeSeparationController.php` | the page and one record; one employee's |
| `Requests/StoreSeparationRequest.php`, `UpdateSeparationRequest.php`, `SeparationsIndexRequest.php` | |
| `Resources/SeparationResource.php` | |
| `app/Modules/Attendance/Services/LastDuty.php` | whether the attendance of a last day is over |
| `app/Modules/Approvals/Contracts/DecidedInPerson.php` | a step nobody else may take, and a refusal that needs a reason |
| `app/Console/Commands/CloseSeparations.php`, `SendSeparationReminders.php` | `hr:separations-close`, `hr:separations-daily` |

Tests go in `tests/Feature/HR/Separations/`, on a trait `SeparationFixtures`.

---

### Task 1: The table, the model and the permission

**Files:**
- Create: the two enums, the model, `database/migrations/HR/2026_12_31_090000_create_employee_separations_table.php`
- Modify: `Models/Employee.php`, `Policies/EmployeePolicy.php`, `app/Providers/AppServiceProvider.php` (morph map), `app/Modules/Auth/Resources/AuditTargetStub.php`, `AuditLogDetailResource.php`, `app/Modules/Auth/Support/PermissionReach.php`, `database/seeders/PermissionSeeder.php`
- Test: `SeparationFixtures.php`, `SeparationTablesTest.php`, `tests/Unit/HR/SeparationReasonTest.php`, `tests/Feature/Auth/PermissionSeederTest.php`

**Interfaces — Produces:**
- `SeparationReason: int`, cases `Resignation`, `Dismissal`, `ContractEnd`, `Transfer`, `Retirement`, `Death`, `Other` = 1…7: `label()`; `needsApproval(): bool`, false for Transfer and Death; `asks(): ?string`, `'company'` for Transfer, `'explanation'` for Other, else null; `describe(): {value, label, asks, needs_approval}`.
- `SeparationStatus: int`, cases `Pending`, `Approved`, `Closed`, `Rejected`, `Cancelled` = 1…5: `label()`, `isOpen()`, `toArray()`.
- Columns: `employee_id` (cascade), `reason` unsigned tiny, `company` string 150 null, `explanation` string 500 null, `starts_on` date null, `last_day` date, `note` string 1000 null, `status` unsigned tiny, `department_id` → departments null (the unit they manage, so that the record still names it after it is handed over; null on delete), `next_manager_id` → employees null, `leave_vacant` boolean null, `recorded_by`, `cancelled_by` → users null, `cancel_reason` string 500 null, `approved_at`, `closed_at` null, `handover` json null, `notified_7_at`, `notified_1_at`, `overdue_notified_at`, `failed_notified_at` null, `timestamps()`. Indexes `(employee_id, last_day)`, `(status, last_day)`.
- `EmployeeSeparation` (`HasAuditLog`): `employee()` (with trashed), `unit()`, `nextManager()`, `recorder()`, `canceller()`, `approval(): MorphOne`; scopes `open()`, `inState(SeparationStatus)`.
- `Employee::separations(): HasMany`; `Employee::openSeparation(): HasOne`; scopes `notLeaving()` (no approved record) and `unrecorded()` (منتهي الخدمة, no closed record).
- Morph alias `employee_separation`, «إنهاء خدمة»; audit values need `['hr.separations.manage']`.
- `EmployeePolicy::manageSeparations(User, Employee): Response`.
- Fixtures: `leaver(array $with = []): Employee` نشط, hired 2020-01-01, in a unit, with an account; `hr(array $extra = [], ScopeType $scope = ScopeType::Company, ?int $unitId = null, ?Employee $employee = null): User` acting, with `hr.employees.view` and `hr.separations.manage`; `gm(): User` the manager of a الإدارة العامة unit, with an account; `separationOf(Employee, string $lastDay, array $extra = []): EmployeeSeparation` a row, معتمد unless said, with `termination_date` written when معتمد; `at(string $companyTime): void` sets the clock; `day(int $offset): string` counts from the day the test began. Added by the task that first needs them: `managerLeaving(string $lastDay): array{0: Department, 1: Employee, 2: Employee}` a unit, its manager with an approved record, and the successor it names (Task 6); `undecidedLeave(Employee): LeaveRequest` and `undecidedSwap(Employee): ShiftSwap`, filed through their own services (Task 4); `approvedByGm(Employee, string $lastDay, int $reason, ?string $note): EmployeeSeparation`, recorded by another HR user and approved through the API (Task 9).

- [ ] **Step 1: Write the failing tests.** `PermissionSeederTest`: `TOTAL = 61`, the permission in its sorted place. `SeparationReasonTest`: `describe()` of the seven, exactly as above. `SeparationTablesTest`:

```php
public function test_who_left_without_a_record(): void
{
    $old = $this->leaver(['status' => EmployeeStatus::Terminated]);
    $done = $this->leaver(['status' => EmployeeStatus::Terminated]);
    $this->separationOf($done, $this->day(-30), ['status' => SeparationStatus::Closed]);
    $this->leaver();

    $this->assertSame([$old->id], Employee::query()->unrecorded()->pluck('id')->all());
}

public function test_an_open_record_blocks_deleting(): void
{
    $employee = $this->leaver();
    $record = $this->separationOf($employee, $this->day(10));
    $this->actingAsAdmin();

    $this->deleteJson("/api/hr/employees/{$employee->id}")->assertConflict();
    $this->assertNotSoftDeleted($employee);

    $record->update(['status' => SeparationStatus::Cancelled]);
    $this->deleteJson("/api/hr/employees/{$employee->id}")->assertOk();
}
```

- [ ] **Step 2: Run them.** `php vendor/bin/phpunit tests/Feature/HR/Separations tests/Unit/HR tests/Feature/Auth` — Expected: FAIL (class not found).
- [ ] **Step 3: Implement.** The refusal is in `Employee::deleting`, so every path meets it: «أُلغِ إنهاء خدمته أولاً، ثم احذف السجل.»
- [ ] **Step 4: Run again.** Expected: PASS, `MorphMapTest` and `AuditTargetStubTest` included.

---

### Task 2: Recording, and the unit they manage

**Files:**
- Create: `Support/SeparationDetails.php`, `Exceptions/SeparationException.php`, `Services/EmployeeSeparations.php`, `UnitSuccession.php`, `Requests/StoreSeparationRequest.php`, `Controllers/EmployeeSeparationController.php`
- Modify: `routes.php`, `app/Modules/Departments/Models/Department.php`, a new `app/Modules/Departments/Exceptions/ManagerIsLeavingException.php`
- Test: `RecordSeparationTest.php`, `UnitSuccessionTest.php`

**Interfaces — Produces:**
- `POST /api/hr/employees/{employee}/separations`: `reason`, `company`, `explanation`, `last_day` (Y-m-d), `next_manager_id`, `leave_vacant`, `note`. **201**, «سُجّل إنهاء الخدمة.»
- `final readonly class SeparationDetails(SeparationReason $reason, string $lastDay, ?string $company, ?string $explanation, ?string $note, ?int $nextManagerId, bool $leaveVacant)`: `columns(): array`, with `company` and `explanation` null unless the reason asks for them.
- `EmployeeSeparations::PERMISSION`; `static isOwn(User, Employee): bool`; `static manages(User, Employee): bool`, never one's own; `record(Employee, SeparationDetails, User $by): EmployeeSeparation`.
- `UnitSuccession::unitOf(Employee): ?Department`; `refusal(Employee $next, Department $unit): ?string`, why this person cannot take it; `check(Employee $leaver, ?int $nextManagerId, bool $leaveVacant): ?Department`, the unit, or a `ValidationException` on the field.

- [ ] **Step 1: Write the failing tests**

```php
public function test_a_record_changes_nothing_yet(): void
{
    $this->gm();
    $employee = $this->leaver();
    $before = $employee->fresh()->getAttributes();
    $hr = $this->hr();

    $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(30), 'note' => 'استقال كتابةً'])
        ->assertCreated()
        ->assertJsonPath('data.state.value', 1);

    $this->assertSame($before, $employee->fresh()->getAttributes());
    $this->assertTrue($employee->user->fresh()->is_active);
    $this->assertSame($hr->id, EmployeeSeparation::sole()->recorded_by);
}
```

| Test | Asserts |
|---|---|
| `test_what_each_reason_asks` | 4 without `company`: 422 on it; 7 without `explanation`: 422 on it; a company sent with 1 is not kept |
| `test_the_last_day` | before `hire_date`: 422 on `last_day`; the hire date itself, last year, today and next year: 201; no `hire_date`: any |
| `test_a_second_is_refused` | 409 while the first is pending and while approved; 201 once refused, cancelled |
| `test_who_may_record` | without the permission 403; another unit's scope 403; one's own 403 «إنهاء خدمتك يسجّله شخص آخر.», the administrator included, whether or not a record is open; an account with no employee 422 |
| `test_general_managers_own` | 422 «عيّن المدير العام الجديد أولاً.», a death included |
| `test_a_managers_unit_is_asked` | neither field: 422 on `next_manager_id`; both: 422; `leave_vacant` alone: 201 and `manager_id` unchanged; for someone who manages nothing, either field: 422 |
| `test_who_may_be_next` | موقوف، منتهي الخدمة, manager of another unit, with an open record, the leaver: 422 each; one refused or cancelled record: accepted |
| `test_a_leaver_cannot_be_made_a_manager` | `PUT /api/departments/{id}` with them: 422 with S9's text and no name; on restoring a unit too; the unit they already manage still saves its other edits |

- [ ] **Step 2: Run them.** Expected: FAIL (404).
- [ ] **Step 3: Implement.** `record()` refuses one's own, then locks the employee (`EmployeePapers::lock()`), then looks for an open record. The department's rule runs beside `refuseSecondUnit`, only when `manager_id` is dirty or on restoring. The route has `permission:hr.separations.manage` and `can:manageSeparations,employee`. The response is `['id', 'state']` until Task 10.
- [ ] **Step 4: Run** `tests/Feature/HR/Separations tests/Feature/Departments`. Expected: PASS.

---

### Task 3: The approval

**Files:**
- Create: `app/Modules/Approvals/Contracts/DecidedInPerson.php`, `Services/SeparationOutcome.php`, `Controllers/SeparationController.php` (`cancel` alone; Task 10 adds the rest)
- Modify: `routes.php`, `EmployeeSeparation.php` (`Approvable`, `RestrictsApprovalVisibility`, `DecidedInPerson`), `EmployeeSeparations.php`, `app/Modules/Approvals/Services/ApprovalService.php`, `Resources/ApprovalResource.php`, `ApprovalListResource.php`, `Enums/SkipReason.php`
- Test: `SeparationApprovalTest.php`, and one case in the engine's own tests for `cancel()`'s new argument

**Interfaces:**
- Consumes: `UnitManagers::generalManager()`, `ApprovalRoute::sequential(RejectionPolicy::Ends, StepDefinition::namedEmployee($id))`.
- Produces:
  - `interface DecidedInPerson { public static function reassignmentRefusal(): string; }`: `reassign()` throws it, `can_reassign` is false, and `act()` refuses a rejection with no note, 422 on `note`: «اكتب سبب الرفض.»
  - `ApprovalService::cancel(Approval $approval, SkipReason $because = SkipReason::ClosedByAdministrator): Approval`; `SkipReason::RequesterLeft = 7`, «أُغلقت بانتهاء خدمة مقدِّم الطلب».
  - `SeparationOutcome::approve(EmployeeSeparation): void` (locks the employee; status, `approved_at`, `termination_date` by S7), `reject(EmployeeSeparation): void`, `cancel(EmployeeSeparation, ?User $by, ?string $reason): void` (clears `termination_date` if it was approved).
  - `EmployeeSeparations::cancel(EmployeeSeparation, string $reason, User $by): void`. `POST /api/hr/separations/{separation}/cancel` with `reason` (3 to 500): «أُلغي إنهاء الخدمة.»
  - `approvalSummary()`: title «إنهاء خدمة: {name}», line «{reason} · آخر يوم {last_day}»; «نقل إلى شركة شقيقة ({company})» for a transfer.

- [ ] **Step 1: Write the failing tests**

```php
public function test_approving_writes_the_last_day_and_nothing_else(): void
{
    $gm = $this->gm();
    $employee = $this->leaver();
    $this->hr();
    $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => 1, 'last_day' => $this->day(30)])->assertCreated();
    $step = ApprovalStep::sole();

    Sanctum::actingAs($gm);
    $this->getJson('/api/me/approvals')->assertJsonPath('data.0.subject.title', "إنهاء خدمة: {$employee->full_name}");
    $this->postJson("/api/approvals/{$step->approval_id}/steps/{$step->id}/approve")->assertOk();

    $record = EmployeeSeparation::sole();
    $this->assertSame(SeparationStatus::Approved, $record->status);
    $this->assertNotNull($record->approved_at);
    $this->assertSame($this->day(30), $employee->fresh()->termination_date->toDateString());
    $this->assertSame(EmployeeStatus::Active, $employee->fresh()->status);
    $this->assertTrue($employee->user->fresh()->is_active);
}
```

| Test | Asserts |
|---|---|
| `test_a_refusal_leaves_the_employee` | no note: 422 on `note`; with one: مرفوض, every employee column as before |
| `test_a_death_or_a_transfer_needs_none` | معتمد at once, no approval row, `termination_date` written; also with the top post empty |
| `test_the_general_manager_records_it` | معتمد at once, no approval row |
| `test_nobody_to_approve` | post empty; its holder's account disabled: 422, and no row is left |
| `test_the_step_stays_with_the_general_manager` | reassigning with `approvals.reassign`: 422; `can_reassign` false on the chain and the list, for the administrator too |
| `test_the_post_changes_hands` | the old one approving: 422 with S5's text; refusing: allowed; the request cancelled and recorded again goes to the new one |
| `test_withdrawing_and_cancelling` | the recorder's `withdraw`: ملغى; another holder's `cancel` while pending: ملغى, with reason and name, the approval closed; approved then cancelled: `termination_date` null; closed, refused or already cancelled: 409; no reason: 422; one's own: 404 |
| `test_a_cancelled_request_cannot_be_approved` | the engine's 422, the state still ملغى |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Death, transfer and المدير العام recording call `SeparationOutcome::approve()` in `record()`'s transaction. `canBeApproved()` holds S5's refusal and «آخر يوم عمل قبل تاريخ التعيين.» when the hire date has moved past it. `cancel()` on a pending record goes through the engine with `ClosedByCancellation` first, then writes who and why; so the approval is always locked before the employee. `mayReadApprovalsWithoutBeingParty()` answers false: holders read the decision on the record.
- [ ] **Step 4: Run** `tests/Feature/HR/Separations tests/Feature/Approvals tests/Feature/Documents tests/Feature/Leave`. Expected: PASS.

---

### Task 4: The handover list

**Files:**
- Create: `Services/HandoverList.php`
- Test: `HandoverListTest.php`

**Interfaces — Produces:**
- `HandoverList::for(Employee, ?string $lastDay, string $today): array`:

```php
[
    'tasks'          => ['count' => 2, 'titles' => ['…', '…']],   // open, by due date, at most 50 titles
    'series'         => 1,                                          // not stopped, not past their end
    'approvals'      => 2,                                          // pending steps of theirs, at any order
    'documents'      => 1,                                          // the same, whose subject is a document
    'evaluations'    => 1,                                          // evaluator, entry open, manager's part not sent
    'own_requests'   => ['leaves' => 1, 'swaps' => 0],              // theirs, undecided
    'leave_after'    => [['from' => '2027-02-01', 'to' => '2027-02-05']],
    'leave_left'     => 9,                                          // days, the last day's year
    'to_settle'      => 6,                                          // tasks + approvals + documents + evaluations
]
```

- `HandoverList::countsFor(array $employeeIds, string $today): array<int, array{tasks: int, approvals: int, documents: int, evaluations: int, to_settle: int}>`, in four queries whatever the number.

- [ ] **Step 1: Write the failing tests.** One employee with one of each line, asserting the whole array; one with none, asserting every line zero or empty; `test_what_does_not_count`: a task accepted or cancelled, one they only assigned or collaborate on, a stopped series, a step already decided or on a closed approval, an evaluation submitted or past entry, a leave approved that ends on the last day, someone else's swap in which they are the partner. `test_the_page_asks_a_fixed_number_of_queries`: 2 people and 12 people, the same count.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Steps are counted at any order, since each has to be reassigned, not only the one whose turn it is. `leave_after` is approved leave with `end_date` after the last day, from the later of its start and the day after.
- [ ] **Step 4: Run again.** Expected: PASS.

---

### Task 5: When a last day is over

**Files:**
- Create: `app/Modules/Attendance/Services/LastDuty.php`
- Test: `tests/Feature/Attendance/LastDutyTest.php`, on the schedule fixtures of `ShiftReportsTest`

**Interfaces — Produces:** `LastDuty::isOver(Employee $employee, string $lastDay, CarbonInterface $now): bool`

- [ ] **Step 1: Write the failing tests**

| Test (company time) | Asserts |
|---|---|
| `test_an_ordinary_day` | last day 2027-01-31: 23:59:59 no; 2027-02-01 00:00 yes, a check-in with no check-out included; no schedule: the same |
| `test_a_night_shift` | duty 22:00–06:00 from the last day, checked in: 00:00 no; 05:00 no; checked out at 06:05: yes from then; never checked out: 09:59 no, 10:00 yes |
| `test_not_yet_checked_in_at_midnight` | the same duty with no check-in: 00:00 no, 10:00 yes |
| `test_the_night_before` | a duty that began the day before the last day and ended on it does not hold it |
| `test_long_past` | a last day two months ago: yes |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** by S10: false while `$now` is on the last day or before; then `ExpectedShifts::dutyOn($employee, $lastDay)`: over if it is null, if it ends on the last day, if `closesAt` has passed, or if an accepted check-out stands for that `shift_date`.
- [ ] **Step 4: Run** `tests/Feature/Attendance`. Expected: PASS.

---

### Task 6: Closing

**Files:**
- Create: `Services/SeparationClosing.php`, `app/Console/Commands/CloseSeparations.php`
- Modify: `UnitSuccession.php`, `SeparationOutcome.php`, `Models/Employee.php` (`recordPostingChange`), `Services/EmployeeAssignmentService.php`, `app/Modules/Leave/Models/LeaveRequest.php` (S14), `routes/console.php`
- Test: `CloseSeparationsTest.php`

**Interfaces:**
- Consumes: `LastDuty::isOver`, `HandoverList::for`, `ApprovalService::cancel(…, SkipReason::RequesterLeft)`.
- Produces:
  - `SeparationClosing::run(CarbonInterface $now): array{closed: int, failed: int}`; `close(EmployeeSeparation, CarbonInterface $now): bool`, false when it was not to be closed.
  - `UnitSuccession::handOver(EmployeeSeparation): array{unit: ?Department, manager: ?Employee, unavailable: bool}`: gives the unit if they still manage it; empties it by choice, or when `refusal()` now says no.
  - `hr:separations-close`, hourly, `withoutOverlapping()`.
  - On the record at closing: `status`, `closed_at`, `starts_on` = `hire_date`, `handover` with Task 4's lines and `unit`: `{id, name, manager_id, manager_name, vacant, unavailable}` or null.

- [ ] **Step 1: Write the failing tests**

```php
public function test_everything_happens_together(): void
{
    [$unit, $employee, $next] = $this->managerLeaving($this->day(0));   // معتمد, $next named
    $leave = $this->undecidedLeave($employee);
    $swap = $this->undecidedSwap($employee);
    $token = $employee->user->createToken('phone');

    $this->at($this->day(0).' 23:59');
    $this->artisan('hr:separations-close')->assertSuccessful();
    $this->assertSame(EmployeeStatus::Active, $employee->fresh()->status);

    $this->at($this->day(1).' 00:00');
    $this->artisan('hr:separations-close')->assertSuccessful();

    $record = EmployeeSeparation::sole();
    $this->assertSame([SeparationStatus::Closed, '2020-01-01'], [$record->status, $record->starts_on->toDateString()]);
    $this->assertSame(EmployeeStatus::Terminated, $employee->fresh()->status);
    $this->assertFalse($employee->user->fresh()->is_active);
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);
    $this->assertSame($next->id, $unit->fresh()->manager_id);
    $this->assertSame(['leaves' => 1, 'swaps' => 1], $record->handover['own_requests']);
    $this->assertSame(LeaveStatus::Cancelled, $leave->fresh()->status);
    $this->assertNull($leave->fresh()->cancelled_by);
    $this->assertSame(ShiftSwapStatus::Withdrawn, $swap->fresh()->status);
    $this->assertSame($this->day(0), $employee->assignments()->sole()->to_date->toDateString());
}
```

| Test | Asserts |
|---|---|
| `test_what_is_not_closed` | pending after its last day; cancelled; refused; an approved one tomorrow; a night shift still running |
| `test_a_missed_run_is_made_up` | last days 1, 5 and 40 days ago: one run closes the three |
| `test_a_late_approval_closes_at_once` | the approval's own answer 200, and after it مغلق with the recorded last day; a death recorded for yesterday the same; attendance recorded meanwhile stays |
| `test_one_failure_leaves_the_others` | the first throws inside its transaction (a listener on the posting's update): nothing of it changed, its unit included; the second is closed; `failed` 1; the next run closes it |
| `test_closing_twice_does_it_once` | `close()` on a stale copy: false, no second notification, handover unchanged |
| `test_a_successor_who_cannot_take_it` | successor by now manages another unit; is leaving; is موقوف: closed, `manager_id` null, `unavailable` true |
| `test_the_unit_was_given_to_someone_else` | that manager stays |
| `test_a_posting_after_the_last_day` | current posting begun 3 days after the last day: ends on its own first day, no error |
| `test_editing_a_leaver_opens_no_posting` | unit and title edited after closing: no new posting; `POST …/assignments`: 422 «انتهت خدمة هذا الموظف.» |
| `test_a_suspended_employee_is_closed_too` | موقوف becomes منتهي الخدمة |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** One record, one transaction, `attempts: 3`, in this order: their undecided leave and swap approvals locked, by id; the employee; the record re-read under the lock, returning false unless it is معتمد and due; the handover list; those approvals closed; the unit; status; posting; the record. Each record is caught apart, reported, and `failed_notified_at` set once. `SeparationOutcome::approve()` calls `close()` in `DB::afterCommit`, inside `rescue()` (S6).
- [ ] **Step 4: Run** `tests/Feature/HR tests/Feature/Leave tests/Feature/Scheduling`. Expected: PASS.

---

### Task 7: The two fields leave the employee form; contracts stop asking

**Files:**
- Modify: `Requests/EmployeeRequest.php`, `Services/EmployeeService.php`, `Models/EmployeeContract.php` (`scopeEndingWithin`)
- Test: `EmployeeFormTest.php`, `ContractsOfLeaversTest.php`; change `TerminationDisablesAccountTest::test_terminating_through_the_api_disables_the_account_too` and `EmployeeClassificationTest:226` to what follows

**Interfaces — Produces:** on `PUT/PATCH /api/hr/employees/{id}`, a value equal to the present one passes and any other is **422** on its field:

| Sent | Refused with |
|---|---|
| `status: 3` for someone employed | «تُنهى الخدمة من «إنهاء الخدمة».» |
| `status: 1` or `2` for someone منتهي الخدمة | «انتهت خدمة هذا الموظف، ولا تُغيَّر حالته من هنا.» |
| `termination_date`, any other date, on creation too | «يُسجَّل آخر يوم عمل من «إنهاء الخدمة».» |

- [ ] **Step 1: Write the failing tests.** The table above; 1 to 2 and back pass; the whole record sent back unchanged passes; `status: 3` on creation passes, its account disabled as today; S12: `null` clears a leftover date, and is 422 with an approved record; for one's own record `null` passes and changes nothing, and any date is refused, whether or not one is stored. `test_the_import_ends_nobody`: a file row for someone employed and one for someone gone leave both statuses. `test_no_reminder_once_approved`: a contract ending in 30 days with an approved record: HR, employee and manager get none, and it is not in the manager's list; with a pending one they do; cancelled, they do again.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** `termination_date` never reaches the service but as S12's null.
- [ ] **Step 4: Run** `tests/Feature/HR tests/Feature/Performance`. Expected: PASS.

---

### Task 8: Who is told

**Files:**
- Create: `Services/SeparationNotifier.php`, `SeparationReminders.php`, `app/Console/Commands/SendSeparationReminders.php`
- Modify: `NotificationEventCatalogue.php`, `SeparationOutcome.php`, `SeparationClosing.php`, `routes/console.php`
- Test: `SeparationNotificationsTest.php`, `SeparationRemindersTest.php`

**Interfaces — Produces:** `hr:separations-daily`, 08:00 company time; `SeparationReminders::run(string $today): array{soon: int, overdue: int}`.

| Type, title | To | Body |
|---|---|---|
| `separation.decided` «قرار في إنهاء خدمة» | recorder; not when approved as recorded | «اعتُمد إنهاء خدمة أحمد سعيد. آخر يوم عمل: 2027-01-31.» / «رُفض إنهاء خدمة أحمد سعيد: {سبب الرفض}» |
| `separation.approved` «موظف لديك تنتهي خدمته» | direct manager, unless they approved or recorded it | «أحمد سعيد، آخر يوم عمل: 2027-01-31.» |
| `separation.cancelled` «أُلغي إنهاء خدمة» | of an approved one: المدير العام and the direct manager (S2), but not whoever cancelled | «أحمد سعيد يبقى على رأس عمله.» |
| `separations.attention` «إنهاء خدمة يحتاج متابعة» | HR | 7 and 1 day: «أحمد سعيد، آخر يوم عمل: 2027-01-31. ما زال مفتوحاً: 6.» · no decision: «مضى آخر يوم عمل لأحمد سعيد (2027-01-31) دون قرار، وما زال حسابه يعمل.» · failed: «تعذّر إغلاق خدمة أحمد سعيد. تُعاد المحاولة كل ساعة.» |
| the same, «انتهت خدمة موظف» | HR | «أحمد سعيد، آخر يوم عمل: 2027-01-31. بقي مفتوحاً: 6.», and «وحدته بلا مدير: تعذّر تسليمها إلى سعاد علي.» when so |
| `unit.manager_assigned` «أصبحت مديراً لوحدة» | the next manager | «وحدة إدارة المشاريع.» |

HR is `PermissionHolders::of()` filtered by `EmployeeSeparations::manages()`. All point at the record but the direct manager's and the next manager's, which point at nothing: neither may open it.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_reminders_by_notice` | mornings −8 … +1 for a last day on 0. Approved 30 days ahead: on −7 and −1. Approved 5 days ahead: on −1 only. Approved on −7 after 08:00: on −6, then −1. Approved on 0: none. No run on −7 and −6: one on −5 |
| `test_no_decision` | pending, last day yesterday: HR told once, and not the next morning; last day today: not yet |
| `test_who_is_told_at_each_moment` | the table, by exact recipients and bodies, for: an approval, a refusal, a cancellation, a death, a closing, one with a successor, one without |
| `test_the_reason_is_never_sent` | no body or title of any of them holds the reason's label, company, explanation or note |
| `test_the_person_is_told_nothing` | the leaver holds the permission and manages the unit: through all of it, no notification of theirs of these types |
| `test_hr_is_told_in_scope` | another unit's holder: none |
| `test_a_failure_is_told_once` | two failing runs: one message; a message that throws does not undo a closing |
| `test_a_reminder_leaves_no_audit_row` | the four marks, as the contracts' |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** A reminder at N days is due when today is N days before or later, but before the next one's day (the last day itself included for N = 1), it is unmarked, and the company date of `approved_at` is at least N days before the last day. Marks go past the audit trail and before sending; messages after the commit, inside `rescue()`.
- [ ] **Step 4: Run** `tests/Feature/HR/Separations`. Expected: PASS.

---

### Task 9: Kept from the person concerned

**Files:**
- Create: `Support/SeparationPrivacy.php`
- Modify: `Resources/EmployeeResource.php`, `app/Modules/Me/Controllers/MyAttendanceDaysController.php`, `app/Modules/Auth/Services/AuditTrailService.php`, `AuditLogController.php`, `app/Modules/Approvals/Controllers/ApprovalController.php`
- Test: `SeparationPrivacyTest.php`

**Interfaces — Produces:**
- `SeparationPrivacy::trail(Builder $logs, ?int $employeeId): Builder`: without the rows of that person's separations, and of those separations' approvals and steps.
- `SeparationPrivacy::isAbout(Approval $approval, ?int $employeeId): bool`.
- `EmployeeResource`: `termination_date` left out of the reader's own record, at `/api/me/profile` and at `/api/hr/employees`.

- [ ] **Step 1: Write the failing test**

```php
public function test_nothing_tells_the_person_themself(): void
{
    // Works in HR, holds the permission and reads the approvals and the audit log company-wide.
    $me = $this->hr(['approvals.view', 'auth.audit.view', 'auth.audit.viewValues', 'hr.employees.viewSalary', 'hr.employees.update']);
    $this->approvedByGm($me->employee, lastDay: $this->day(40), reason: 2, note: 'سرّ');
    $approval = Approval::sole();
    Sanctum::actingAs($me);

    foreach (['/api/me/profile', "/api/hr/employees/{$me->employee_id}"] as $url) {
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.termination_date');
    }
    foreach (['/api/me/profile', "/api/hr/employees/{$me->employee_id}", '/api/hr/employees', '/api/hr/separations?state=approved',
        '/api/approvals', '/api/auth/audit-logs?per_page=100', '/api/auth/notifications'] as $url) {
        $body = $this->getJson($url)->assertOk()->getContent();
        foreach ([$this->day(40), 'إنهاء من الشركة', 'سرّ'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode(json_decode($body, true), JSON_UNESCAPED_UNICODE), $url);
        }
    }
    $this->getJson('/api/hr/separations/'.EmployeeSeparation::sole()->id)->assertNotFound();
    $this->getJson("/api/hr/employees/{$me->employee_id}/separations")->assertNotFound();
    $this->getJson("/api/approvals/{$approval->id}")->assertNotFound();
}
```

And: `test_the_administrator_is_no_exception`, the same for a super admin linked to an employee, with each audit row of the separation opened by its id: 404. `test_their_calendar_goes_on`: `/api/me/attendance/days` over the month after the last day shows their shifts as before, while HR's grid shows none. `test_others_still_read_it`: a colleague in HR sees the last day on the record, and the rows in the audit log.

- [ ] **Step 2: Run it.** Expected: FAIL (the date is there).
- [ ] **Step 3: Implement.** The controllers answer 404, since `Gate::before` lets an administrator past every policy.
- [ ] **Step 4: Run** `tests/Feature/HR/Separations tests/Feature/Me tests/Feature/Auth tests/Feature/Approvals`. Expected: PASS.

---

### Task 10: The page, one record, correcting it, and those with none

**Files:**
- Create: `Services/SeparationPage.php`, the last two requests, `Resources/SeparationResource.php`
- Modify: `SeparationController.php`, `EmployeeSeparations.php`, `EmployeeSeparationController.php`, `routes.php`
- Test: `SeparationPageTest.php`, `ReadSeparationTest.php`, `CorrectSeparationTest.php`, `UnrecordedTest.php`

**Interfaces — Produces:**
- `GET /api/hr/separations`: `state` (`pending` by default, `approved`, `closed`, `rejected`, `cancelled`, `unrecorded`), `reason`, `department_id`, `from`, `to` (last day), `search`, `per_page`. Open ones by last day, closed ones newest first, `unrecorded` by name. `meta.counts` has the six, under the same filters but `state`. A row: `{id, employee {id, full_name, employee_number, department, job_title}, state, reason, company, last_day, days_left, open: {tasks, approvals, documents, evaluations, to_settle}}`; an `unrecorded` one has `id`, `reason` and `open` null, and `last_day` as stored.
- `GET /api/hr/separations/{separation}`: the row and `explanation`, `note`, `starts_on`, `unit {id, name, next_manager, leave_vacant}` or null, `recorded_by`, `recorded_at`, `approval_id`, `decided_by`, `refusal_note`, `approved_at`, `closed_at`, `cancelled_by`, `cancel_reason`, `handover`, and `can: {decide, cancel, change_unit, correct}`. For holders in scope, and for whoever holds a step of its approval, before and after deciding. Others 403; one's own 404.
- `PATCH` on it. Open: `next_manager_id`, `leave_vacant` only. Closed: `reason`, `company`, `explanation`, `note`, `last_day` only. Any other key 422; refused and cancelled ones 409. `EmployeeSeparations::changeUnit(EmployeeSeparation, ?int, bool, User)`, `correct(EmployeeSeparation, SeparationDetails, User)`.
- `GET /api/hr/employees/{employee}/separations?last_day=` (S3): `{reasons: [describe()], unit: {id, name}|null, handover, current: one open record|null, records: [all, newest first], completes: bool}`.
- `EmployeeSeparations::complete(Employee, SeparationDetails, User): EmployeeSeparation` (S13), chosen by `store()` for someone منتهي الخدمة with no closed record; with one, `POST` is 409 «انتهت خدمة هذا الموظف.»

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_the_page` | each state's rows and the six counts; each filter; order; another unit's and one's own in neither rows nor counts; a closed row's `open` comes from the snapshot, not from today |
| `test_the_page_asks_a_fixed_number_of_queries` | 2 rows and 12 |
| `test_who_opens_a_record` | المدير العام with no permission: 200, handover and note included, before and after deciding; another manager 403; a holder out of scope 403; `can.decide` true for المدير العام alone |
| `test_the_unit_may_change_until_closing` | pending and approved: 200, no new approval; after closing 422; `last_day` on an open one 422; `check()`'s refusals apply |
| `test_a_correction` | last day moved: the record, `termination_date` and the closed posting follow; before `hire_date` 422; the audit log has old and new; the approval, status and account untouched |
| `test_before_anything_is_sent` | `reasons`, the unit, the handover for `last_day`; with one open, `current`; the refused and cancelled ones in `records` |
| `test_completing_one_with_no_record` | مغلق, no approval, `approved_at` null, `handover` null, last day and posting's end written, status and account as they were, nobody notified; gone from `unrecorded` |
| `test_completing_a_manager_who_has_gone` | the unit is asked for, and handed over at once; the top unit's: 422 |
| `test_the_contract_of_the_resource` | the exact keys of the row and of the record |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The record's route has no `permission:`; `SeparationController` answers through one method, `EmployeeSeparations::mayRead(User, EmployeeSeparation): bool`, after the 404 for one's own. In a correction the posting that follows is the last one, when it ended on the old last day.
- [ ] **Step 4: Run** `tests/Feature/HR`. Expected: PASS.

---

### Task 11: The contract with the clients, the engines, the whole suite

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (§2 permission; §6 notifications and alias; §7 the manager's refusal; §8.1 the two fields; new §8.10 إنهاء الخدمة; §9; §10; §15 `DecidedInPerson`, skip reason 7; §17.1), `postman/Alraqi-ERP.postman_collection.json` (new folder `HR - End of service`; its variables untouched), `docs/START_HERE.md` §2 and §10, the spec (status, and a §15 with S1–S14)
- In `START_HERE.md`, lines 1679 to 1682 still call the `contracts-new-manager` branches unmerged: both were merged on 2026-12-31 (backend `a4e2fc6`, dashboard `cd309b6`).

- [ ] **Step 1: Write the documentation.** Each endpoint: who, parameters, a real answer taken from a test, every refusal with its text. State plainly what changes for clients already built: `status` and `termination_date` on the employee form, the key missing on one's own record, a refusal that needs a note.
- [ ] **Step 2: Check it.** Every route of `php artisan route:list --path=separations` is in the doc and in Postman; the JSON parses; the collection's `variable` block is byte for byte as before.
- [ ] **Step 3: The migration and the new tests on MySQL 8 and MariaDB,** on throwaway databases, never `raqi_erp`. Expected: they run, and `tests/Feature/HR/Separations` passes on both. There too, with two connections: two closings of one record, closing once; an approval against a cancellation, one winning and the other refused; a closing against a decision on the leaver's own leave, both finishing.
- [ ] **Step 4: The whole suite,** in parallel parts, and `php vendor/bin/pint --test`. Expected: no failure; the 2,819 earlier tests, two of them changed by Task 7, and the new ones.
- [ ] **Step 5: One independent review** of the whole change against the spec and the Review Focus, by a fresh reviewer; its findings settled test-first.

---

## Left for later parts

- **Part 2, returning:** «إعادة إلى العمل», the periods, the import's message pointing to it, and what attendance, evaluations and contracts do with a second period. Until it is built, someone whose service was closed by mistake cannot be brought back through the system.
- **Part 3, the dashboard.** Its employee form still sends the two fields, so this part, part 2 and part 3 are deployed together.
- Running the migration and the seeder on `raqi_erp`, and granting `hr.separations.manage` with `hr.employees.view` to at least two people, wait for the owner's word.
