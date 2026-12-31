# End of service, part 2 — returning, backend — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR brings someone منتهي الخدمة back to work on the same record, with a second period, and nothing reads the months between as work.

**Architecture:** No migration. A closed `employee_separations` row is a finished period; the present one is `employees.hire_date` to `termination_date`. `WorkPeriods` is the only place that puts them together, and every reader asks it. `EmployeeReturns` is the only place a return is made.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-31-end-of-service-design.md` (approved 2026-12-31): §10, the two rows of §12 left over, step 2 of §13, and what §15 left for this part. Not the screens (part 3). Base: branch `end-of-service` at `2e1efd6`; the work goes on in the same branch, since the parts are deployed together.

**Commits:** the owner decides them. No task commits; each ends with its tests green and Pint clean.

## Global Constraints

- "The return date is after the last day and not in the future. It needs no approval." (§10)
- "**The same record, with a new period** (H17). Nothing from before changes: postings, contracts, papers, attendance and evaluations." (§10)
- "The days between two periods are not employment: no absence in attendance, no days in an evaluation. Someone who left and returned in one quarter is evaluated once, on the days they worked." (§10)
- "**The account stays disabled** until someone who may manage accounts enables it." "They do not get their old unit back." (§10)
- "Until it is completed, they cannot be returned to work." (§11)
- "Nobody records, cancels or reads their own, the administrator included." (§9) It holds for a return too.
- With `hr.employees.view` alone: the dates of the periods, never the reason. (§9, §10)
- Permission `hr.separations.manage`, row-scoped. No new permission.
- Days are company dates: `AttendanceCalendar::today()`. The last day and the return date are both working days.
- Lock the employee first, and read nothing in the transaction before that lock: MySQL would fix what it sees at the first read.
- `API_BUILD_STANDARD.md`: thin controllers with `ApiRespond`, form requests, Arabic messages, `audit` middleware, a key left out means "you may not see this", fixed query counts on lists, Pint clean.
- Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` or `schema:dump`; `raqi_erp` is not touched. Never open or repeat the values of the Postman collection's variables.

## Decisions this plan makes (R1–R12)

Those marked ★ settle something the design left open; the owner should know them.

- **R1 ★ — What was still theirs is theirs again:** their work schedule, tasks and approvals nobody moved, and approved leave with days after the return. A recurring series that stopped stays stopped. The form names the schedule they would come back to, so HR can change it on its own screen. *Cost if wrong:* a guard is back on the old cycle until HR changes it.
- **R2 ★ — Days count from the return date, as after a hiring.** With a date in the past, the days without a check-in show as absence until HR excuses them. That includes a closing made by mistake and put right days later.
- **R3 ★ — A task that fell due between the two periods counts in no evaluation,** monthly board or task statistic. It stays on the person's list.
- **R4 ★ — With no contract since the return, they show as «بلا عقد»,** not «عقده منتهٍ»; whoever's employment type needs none shows nothing. The old one shows its last day in the history.
- **R5 ★ — After a return, the first period's first day can no longer be corrected.** `hire_date` is the present period's. If HR counts seniority from the first hiring (H17), piece 10 may need such a correction; it is not built here.
- **R6 — The unit is required;** title, grade and employment type are kept when left out. The grade is a pay field, so writing or reading it needs `hr.employees.viewSalary` over both units, as on the employee form. The new unit must be in the caller's scope.
- **R7 — `hire_date` may not be emptied after a return,** and must stay after the previous period's last day.
- **R8 — While someone is منتهي الخدمة, correcting `hire_date` moves the record's `starts_on` with it.** Part 1 left it frozen.
- **R9 — Correcting an earlier period's last day changes that period alone,** and it must stay before the next one begins. In part 1 it would overwrite the present last day once there are two records.
- **R10 — The import never writes `hire_date` for someone who has returned:** the workbook holds the first one. The report says so when the two differ.
- **R11 — Return is after the last posting's end as well.** A late approval can leave a posting that ended after the last day (part 1, S11); two postings may not share a day.
- **R12 — Nobody is notified of a return;** §8 names no one. Who did it and when is in the audit log.

## Review Focus

- **Someone who leaves, returns, and leaves again,** with two or three closed records. Expected: each correction, posting and first day belongs to its own period. Task 4 `test_correcting_the_first_of_two`, Task 1 `test_three_periods`.
- **A closing by mistake, returned on the day after.** Expected: no day between, no day missing from the month, the quarter or attendance. Task 5 `test_a_return_on_the_next_day_leaves_no_gap`, Task 6 `test_back_the_next_day_is_a_whole_quarter`.
- **A cycle started after the return, for a quarter before it.** Expected: they are evaluated on the days of the first period, though `hire_date` is later than the quarter. Task 6 `test_the_quarter_before_the_return`.
- **HR runs the import again after someone returned.** Expected: the return date, the postings and the periods stay. Task 8 `test_a_returner_keeps_the_return_date`.
- **Two people return the same person at once,** or one corrects the last day while another returns them. Expected: one return, and no overlap. Task 3 `test_a_second_return_is_refused`, Task 4, and Task 9 with two connections.

## File structure

| File (`app/Modules/HR/…` unless said) | Responsibility |
|---|---|
| `Support/WorkPeriod.php`, `WorkPeriods.php` (new) | one period; a person's periods, the days between, what falls in a range |
| `Services/EmployeeReturns.php` (new) | makes a return, and says what the form starts from |
| `Requests/ReturnToWorkRequest.php` (new) | |
| `Controllers/EmployeePeriodController.php` (new) | the return and the periods |
| `Support/HireDateGuard.php`, `Models/Employee.php` | the hire date and postings of the present period |
| `Support/ContractHistory.php` | a contract ends with its period |
| `app/Modules/Attendance/Services/AttendanceDays.php`, `Tasks/Services/TaskPerformance.php`, `Performance/Services/CyclePeople.php`, `QuarterDays.php`, `Reports/MonthlyBoard.php` | leave out the days between |
| `Import/EmployeeImporter.php` | R10, and the message |

Tests go in `tests/Feature/HR/Separations/`, on `SeparationFixtures`, unless said. Added to the trait in Task 1: `returned(string $lastDay, string $back, array $with = []): Employee`, hired 2020-01-01, one closed record, its posting ended, back at work with a second posting, written as `EmployeeReturns` would leave them.

---

### Task 1: The periods

**Files:**
- Create: `Support/WorkPeriod.php`, `Support/WorkPeriods.php`
- Modify: `Models/Employee.php`, `SeparationFixtures.php`
- Test: `WorkPeriodsTest.php`

**Interfaces — Produces:**
- `Employee::pastPeriods(): HasMany` the closed records, by `last_day` then `id`. `Employee::scopeEmployedBetween(Builder, string $from, string $to)`: the present rule of `MonthlyBoard::employed()` (which stays, and calls it), or a closed record with `last_day >= $from` and `starts_on` null or `<= $to`.
- `WorkPeriod` readonly: `?string $from`, `?string $to`, `?EmployeeSeparation $record`.
- `WorkPeriods::of(Employee): self`, reading `pastPeriods` (loaded if missing):
  - `all(): list<WorkPeriod>`, oldest first. Employed: every closed record, then `hire_date` to `termination_date` with no record. منتهي الخدمة: the closed records alone; with none, `hire_date` to `termination_date`.
  - `previousEnd(): ?string` the last day of the period before the present one: of the last closed record for someone employed, of the one before it for someone who has left; null in a first period.
  - `after(EmployeeSeparation): ?string` the first day of the period after that record, null when none.
  - `within(string $from, string $to): ?array{from: string, to: string, days: int}` first and last day worked in the range, and the days of the periods in it; null when none. Someone منتهي الخدمة whose last day is unknown has none.
- `WorkPeriods::gapsOf(array $employeeIds): array<int, list<array{from: string, to: string}>>`, inclusive, only for those with a day between; one query when nobody has returned. `WorkPeriods::inGap(array $gaps, string $date): bool`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_days_between(): void
{
    $employee = $this->returned('2026-03-31', '2026-05-10');
    $periods = WorkPeriods::of($employee);

    $this->assertSame([['2020-01-01', '2026-03-31'], ['2026-05-10', null]], array_map(static fn (WorkPeriod $one): array => [$one->from, $one->to], $periods->all()));
    $this->assertSame('2026-03-31', $periods->previousEnd());
    $this->assertSame([$employee->id => [['from' => '2026-04-01', 'to' => '2026-05-09']]], WorkPeriods::gapsOf([$employee->id, $this->leaver()->id]));
    $this->assertSame(['from' => '2026-03-01', 'to' => '2026-05-31', 'days' => 31 + 22], $periods->within('2026-03-01', '2026-05-31'));
    $this->assertNull($periods->within('2026-04-01', '2026-04-30'));
}
```

| Test | Asserts |
|---|---|
| `test_three_periods` | left, returned, left, returned: `all()`, both gaps, `after()` of each record; `previousEnd()` is the second last day, and the first one's while منتهي الخدمة the second time |
| `test_someone_who_never_left` | one period; `previousEnd()` null; no gap; `within()` stops at an approved last day |
| `test_who_left_with_no_last_day` | `within()` null |
| `test_a_return_the_next_day` | no gap; `within()` counts every day |
| `test_who_was_employed_between` | the scope: a returner in a range of the first period, in one across both, not in one wholly between; and one row for each person |

- [ ] **Step 2: Run them.** `php vendor/bin/phpunit tests/Feature/HR/Separations/WorkPeriodsTest.php` — Expected: FAIL (class not found).
- [ ] **Step 3: Implement.** The gap after a record runs from the day after its `last_day` to the day before `after()`; none when that is empty.
- [ ] **Step 4: Run again.** Expected: PASS.

---

### Task 2: The hire date belongs to the present period

**Files:**
- Modify: `Support/HireDateGuard.php`, `Models/Employee.php`
- Test: `HireDateOfPeriodsTest.php`; `tests/Feature/HR/HireDatePostingTest.php` stays green unchanged

**Interfaces:**
- Consumes: `WorkPeriods::previousEnd()`.
- Produces: `HireDateGuard::earliestPosting(Employee): ?EmployeeAssignment` answers for the present period: as today in a first period; null while the employee is being returned; else the first one from the stored `hire_date` on. `hireDateViolation()` first refuses, when `previousEnd()` is not null, an empty date («تاريخ العودة إلى العمل مطلوب.») and one not after it («تاريخ التعيين يجب أن يكون بعد آخر يوم من فترة العمل السابقة ({date}).»). `Employee::updated` opens a تعيين posting on `hire_date` for someone back from منتهي الخدمة with no open posting, whether or not the unit, title or grade changed; and carries a corrected `hire_date` to `starts_on` of the last closed record while منتهي الخدمة (R8).

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_correcting_the_return_date` | `PUT /api/hr/employees/{id}` with a later `hire_date`: the second posting moves; the first posting, its record and `starts_on` stay |
| `test_the_return_date_stays_after_the_first_period` | on the last day, before it, and null: 422 on `hire_date`, nothing written; and the same refusal from the model |
| `test_back_in_the_same_unit_opens_a_posting` | `status` and `hire_date` saved with the unit, title and grade unchanged: a new تعيين from `hire_date`; the first one still ends on the last day |
| `test_correcting_the_hire_date_of_someone_who_left` | moved earlier: `starts_on` follows, and the last day may then be corrected to a day before the old hire date; moved past the last day: 422, as today |
| `test_the_second_ending_starts_at_the_return` | a second closing writes `starts_on` = the return date |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** `EmployeeRequest::applyHireDateGuard` skips an empty date today: it must ask the guard whenever `hire_date` is sent. In the `updated` hook the old values are still `getOriginal()`.
- [ ] **Step 4: Run** `tests/Feature/HR`. Expected: PASS.

---

### Task 3: Returning someone

**Files:**
- Create: `Services/EmployeeReturns.php`, `Requests/ReturnToWorkRequest.php`, `Controllers/EmployeePeriodController.php`
- Modify: `routes.php`, `Services/EmployeeSeparations.php` (`form()`), `Requests/EmployeeRequest.php` (message)
- Test: `ReturnToWorkTest.php`, `EmployeeFormTest.php`

**Interfaces — Produces:**
- `POST /api/hr/employees/{employee}/return`, `permission:hr.separations.manage` and `can:manageSeparations,employee`. Body: `returns_on` (required, `Y-m-d`), `department_id` (required, not deleted), `job_title_id`, `organizational_grade` 1–5, `employment_type` (each optional and nullable, kept when left out). Answer 200, «أُعيد الموظف إلى العمل.», `{employee_id, hire_date, account: {id, is_active}|null}`.
- `EmployeeReturns::return(Employee, string $returnsOn, array $place, User $by): Employee`; `EmployeeReturns::startsFrom(Employee, User $reader): ?array`.
- `GET …/separations` gains `return`: null unless they can be returned; else `{earliest, department, job_title, employment_type, organizational_grade, schedule: {id, name}|null, account: {id, is_active}|null}`. `organizational_grade` is left out without the pay reach. A deleted unit or title is null. `schedule` is the assigned one in force today, null for the company's.
- Refusals: own record 403 (`SeparationException::OWN`); not منتهي الخدمة 409 «هذا الموظف على رأس عمله.»; no closed record 409 «أكمِل سبب انتهاء خدمته وآخر يوم عمل أولاً.»; `returns_on` before `earliest` 422 «تاريخ العودة يجب أن يكون بعد {day before earliest}.»; in the future 422 «تاريخ العودة لا يكون في المستقبل.»; a unit out of scope 403, as `EmployeeRequest::passedValidation` does with `placeIn`; a grade without the reach 422 `missing`.
- `EmployeeRequest`'s refusal to change the status of someone who left becomes «يُعاد الموظف إلى العمل من «إعادة إلى العمل» في سجله.»

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_a_return` | نشط, `hire_date` the return date, `termination_date` null, unit, title and type as sent; one more posting, تعيين, open, from the return date; the first posting, contracts, papers and the closed record row for row as before; an audit row with the user |
| `test_the_account_waits` | `is_active` still false and sign-in refused; `account` in the answer; null for someone with none |
| `test_what_is_left_out_is_kept` | only the date and unit sent: title, grade and type as they were |
| `test_the_date` | the last day 422, the day after 200; today 200, tomorrow 422, in company time near midnight; after a posting that ended later than the last day (R11), only the day after that |
| `test_who_may_not_be_returned` | still employed, with an approved leaving, 409; left with no reason on record 409, and 200 once completed; deleted 404 |
| `test_who_may_return_them` | without the permission 403; the old unit out of scope 403; the new one out of scope 403; one's own 403 for HR and for the administrator |
| `test_the_grade_is_a_pay_field` | sent without `viewSalary` 422, the key missing from `return`; with it written and shown |
| `test_a_second_return_is_refused` | 409; one new posting |
| `test_the_old_unit_is_not_theirs_again` | the unit handed over at closing keeps its manager |
| `test_leaving_a_second_time` | record, approve, close after a return: two closed records, each with its own first and last day |
| `test_what_the_form_starts_from` | `return` exact keys; null for someone employed and for one with no record; `schedule` |

- [ ] **Step 2: Run them.** Expected: FAIL (route missing).
- [ ] **Step 3: Implement** one transaction: lock, `refresh()`, check, one `update()` of the employee; Task 2's hook opens the posting.
- [ ] **Step 4: Run** `tests/Feature/HR tests/Feature/Auth`. Expected: PASS.

---

### Task 4: The records and the periods, once there are two

**Files:**
- Modify: `EmployeeSeparations.php` (`correct`), `Resources/SeparationResource.php`, `Services/SeparationPage.php`, `EmployeePeriodController.php`, `routes.php`
- Test: `CorrectSeparationTest.php`, `EmployeePeriodsTest.php`, `SeparationPageTest.php`, `ReadSeparationTest.php`

**Interfaces — Produces:**
- `GET /api/hr/employees/{employee}/periods`, `permission:hr.employees.view` and `can:view,employee`: `{first_hired_on, periods: [{from, to, days, current, reason?, separation_id?}]}`, oldest first; `days` null without both ends. The last two keys only when `EmployeeSeparations::manages()`, null for the present period. One's own is read through `SeparationPrivacy::seenBy()`: no last day of a leaving to come, and no reason of one that has been.
- A record and a row gain `returned_on`: `WorkPeriods::after()`, null when they have not returned.
- `correct()`: a last day not before `after()` is 422 «آخر يوم عمل يجب أن يسبق العودة إلى العمل ({date}).» The posting that follows is the last one begun before `after()`. `termination_date` is written only for the last closed record of someone منتهي الخدمة.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_correcting_the_first_of_two` | someone who left twice: the first record's last day moved: its posting follows; `termination_date`, the second record and the second posting stay |
| `test_a_last_day_stays_before_the_return` | the day before 200, the return date 422 |
| `test_correcting_after_a_return` | someone back at work: `termination_date` stays null, status and account untouched |
| `test_the_periods` | one, two and three periods, exact keys; with `hr.employees.view` alone no `reason` key; out of scope 403 |
| `test_ones_own_periods` | dates of the first period, no reason; with a second leaving approved, `to` of the present one is null |
| `test_returned_on` | in the page's closed rows and in the record; the page asks the same number of queries for 2 rows and 12 |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/HR`. Expected: PASS.

---

### Task 5: Attendance and tasks leave the days between out

**Files:**
- Modify: `app/Modules/Attendance/Services/AttendanceDays.php`, `app/Modules/Tasks/Services/TaskPerformance.php` (`periodTasks`)
- Test: `tests/Feature/Attendance/DaysBetweenPeriodsTest.php`, `tests/Feature/Tasks/TasksBetweenPeriodsTest.php`

**Interfaces — Consumes:** `WorkPeriods::gapsOf()`, `inGap()`, once a call for everyone in it.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_the_days_between_are_off` | grid and monthly report over a month with both ends: the days between are «عطلة» (`Off`), not absent and not expected; the last day and the return date are expected |
| `test_a_return_on_the_next_day_leaves_no_gap` | every scheduled day of the month is expected |
| `test_attendance_recorded_between_is_kept` | a check-in after the last day still shows on its day, and makes nobody late or absent |
| `test_a_task_due_between_is_not_counted` | `summarise()` and `evidence()`: due on the last day and on the return date counted, between not; HR's task statistics agree |
| `test_one_more_query` | 2 people and 12, returned or not: the same number |

- [ ] **Step 2: Run them.** Expected: FAIL, the days between absent.
- [ ] **Step 3: Implement.** In `AttendanceDays` a date in a gap has no shift, beside the existing `$ends` rule. In `periodTasks` the counted due date decides.
- [ ] **Step 4: Run** `tests/Feature/Attendance tests/Feature/Tasks tests/Feature/Leave tests/Feature/Me`. Expected: PASS; a query count raised by the one query is raised in its test by one.

---

### Task 6: Evaluated once, on the days they worked

**Files:**
- Modify: `app/Modules/Performance/Support/CyclePerson.php` (`int $days`, after `$to`), `Services/CyclePeople.php`, `QuarterDays.php`, `Reports/MonthlyBoard.php`
- Test: `tests/Feature/Performance/ReturnedPeopleTest.php`

**Interfaces — Consumes:** `scopeEmployedBetween()`, `WorkPeriods::within()`. `CyclePerson::$days` is `within()['days']`, and `QuarterFigures::$employedDays` takes it.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_left_and_returned_in_one_quarter` | one person, once; `employed_from` the quarter's start, `employed_to` its end; scheduled days without those between; `work_share` from the days of both periods; absences none between |
| `test_too_few_days_in_both` | below the rule's minimum: not issued, «أيام العمل أقل من الحد الأدنى», as for anyone |
| `test_the_quarter_before_the_return` | a cycle started after the return, for the quarter of the last day: their days end on it; placed by the posting they held then |
| `test_a_quarter_wholly_between` | not in the cycle, nor on the monthly board, nor in the report's choices for it |
| `test_back_the_next_day_is_a_whole_quarter` | the same figures as someone who never left |
| `test_the_monthly_board` | the month of the return: attendance and tasks of the days worked; `from` and `to` as in the cycle |
| `test_an_evaluation_already_there_stays` | approved before the return: row for row as before |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** `employedBetween()` in `CyclePeople` keeps its exclusion of المدير العام and its postings, and uses the scope; both it and `MonthlyBoard::for()` load `pastPeriods`.
- [ ] **Step 4: Run** `tests/Feature/Performance`. Expected: PASS.

---

### Task 7: A contract ends with its period

**Files:**
- Modify: `Support/ContractHistory.php`, `Models/EmployeeContract.php` (`scopeEndingWithin`), `Services/EmployeeContracts.php`, `ContractStatusList.php`, `Controllers/EmployeeContractController.php`, `app/Modules/Me/Controllers/MyContractsController.php`
- Test: `tests/Unit/HR/ContractHistoryTest.php`, `tests/Feature/HR/Separations/ContractsAfterReturnTest.php`

**Interfaces — Produces:** `new ContractHistory(iterable $contracts, array $periodEnds = [])`, the last days of the periods that are over; `ContractHistory::of(Employee, iterable $contracts): self` fills them from `pastPeriods`, and every place in `app` that builds a history uses it. A contract begun on or before one of them ends on the first such day at the latest. `last()`, `stateOn()` and `lacksEndFor()` look only at contracts begun after the latest one. `endingWithin()` leaves out a contract begun on or before a closed record's last day.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_the_period_ends_its_contracts` (unit) | open, and signed to a later day: `endOf()` the last day; signed to an earlier one: its own; not in force after it |
| `test_only_contracts_since_the_return_count` (unit) | `last()` null, `Missing` for متعاقد, null for a type that needs none; with a new one, its own state |
| `test_an_old_contract_may_still_be_entered` (unit) | recorded after the return, signed past the last day: `shortenedFrom()` empty |
| `test_a_returner_needs_a_contract` | the page's «بلا عقد» and its count; the record's `counts_until`; the employee's own «عقودي» shows the old one `past` |
| `test_no_reminder_for_the_old_one` | ending in 20 days by its own date: no reminder, no opinion asked, not in the home count |
| `test_the_new_one_is_no_renewal` | recording it tells the employee nothing about a renewal |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The page loads `pastPeriods` with the contracts; its query count grows by one, whatever the rows.
- [ ] **Step 4: Run** `tests/Feature/HR tests/Unit/HR tests/Feature/Me`. Expected: PASS.

---

### Task 8: The import

**Files:**
- Modify: `Import/EmployeeImporter.php`
- Test: `tests/Feature/HR/Import/EmployeeImporterTest.php`

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_a_returner_keeps_the_return_date` | the workbook's first hire date: `updated`, `hire_date` and both postings' dates stay, the free text of the first تعيين still written; an `info` issue on `hire_date`: «عاد هذا الموظف إلى العمل في {date}، فلم يُؤخذ تاريخ التعيين من الملف.»; no such line when they are equal |
| `test_a_former_employee_is_pointed_to_the_return` | left untouched as today, with «انتهت خدمة هذا الموظف في النظام — لم يُحدَّث من الملف. إن عاد إلى العمل فسجّل ذلك من «إعادة إلى العمل» في سجله.» |
| the existing one for a suspended employee | keeps today's sentence |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** `hire_date` is taken out of the attributes before `EmployeeImportFields::changes()`, so the report lists no change that was not made.
- [ ] **Step 4: Run** `tests/Feature/HR/Import`. Expected: PASS.

---

### Task 9: The contract with the clients, the engines, the whole suite

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (§8.1 the refusal's text and `hire_date` after a return; §8.9 `counts_until`; §8.10 the two endpoints, `return`, `returned_on`; §9; §10 two rows; attendance, tasks and evaluation where they define a person's days), `postman/Alraqi-ERP.postman_collection.json` (two requests in `HR - End of service`; its variables untouched), `docs/START_HERE.md` §2 and §10, the spec (status; R1–R12 in §15)

- [ ] **Step 1: Write the documentation.** Each endpoint: who, parameters, a real answer taken from a test, every refusal with its text.
- [ ] **Step 2: Check it.** Every route of `php artisan route:list --path=api/hr` named `return` or `periods` is in the doc and in Postman; the JSON parses; the collection's `variable` block is byte for byte as before.
- [ ] **Step 3: On MySQL 8 and MariaDB,** throwaway databases, never `raqi_erp`: `tests/Feature/HR/Separations`, `ReturnedPeopleTest`, `DaysBetweenPeriodsTest`. With two connections: two returns of one person, one winning and the other 409; a return against a correction of the last day, never overlapping.
- [ ] **Step 4: The whole suite,** in parallel parts, and `php vendor/bin/pint --test`. Expected: no failure; the 2,930 earlier tests and the new ones.
- [ ] **Step 5: One independent review** of this part against the spec and the Review Focus, by a fresh reviewer; its findings settled test-first.

---

## Left for later

- **Part 3, the dashboard:** the page, the form, the record, the approval, «إعادة إلى العمل» and «فترات العمل». Until then nothing here is deployed.
- **Correcting the first period's first day** (R5), if HR's answer to H17 needs it.
- Running the migration and the seeder on `raqi_erp`, and `departments:managers-of-several` before deploying, wait for the owner's word.
