# Performance evaluation, piece 4 — reports and the monthly board — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The eight reports of the evaluation, the annual result, and the monthly board, read on screen through the API.

**Architecture:** One reach rule decides whose results a caller reads (`ReportReach`), and one loader turns the reached evaluations of a period into rows from their **approved versions** (`ResultRows` → `ResultRow`). Each report is a small aggregation over those rows (`PerformanceReports`); none reads scores from the live tables. The monthly board reads attendance and tasks live, counted as criteria 01 and 03 count them, and shows no score.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-16-performance-evaluation-design.md` — §10, §11.5, §13, §14, §15 piece 4, and §17 (H1–H17 and the final review's lines). Base: branch `performance-route` at `e684685`; work on a new branch `performance-reports` cut from it.

## Global Constraints

- "Results come from current approved versions only. On screen only ⚙️: the system has no report export today, and none was asked for." (§13)
- "The monthly board (P16): per employee for a month, attendance figures and task counts, **no scores**. Read live." (§13)
- "Managers see reports and the board for their units; `performance.reports.view` widens that by its scope. An employee is placed in a quarter's report by their unit at its closing, and on the monthly board by their current unit." (§13)
- "**Nobody reads their own details**, whatever they hold: for themselves they are the employee of the first row, in lists, reports and the API alike." (§10)
- "A leaver's evaluation is approved and counted in reports but not published to them." (§10)
- Annual result: "The average of the year's published quarters, one decimal, with the same bands, always beside «من N أرباع». In reports only." (§11.5)
- Bands: ممتاز ≥ 90 · جيد جداً ≥ 75 · جيد ≥ 60 · مقبول ≥ 50 · خطة تحسين < 50, read from the rounded result (§9.3; `Band::of()`).
- "A second attendance or task calculation" is an anti-goal (§1.3): the board reads `AttendanceDays` through `QuarterDays` and `TaskPerformance::summarise()`; nothing counts from the underlying tables.
- Who is over whom is `EntryPeople::over()` and `ManagersToday` (piece 3's final review): never whoever took the post after the person, nor anyone under them today; the board's unit is no step.
- Conventions as pieces 1–3: thin controllers with `ApiRespond`, `PerformanceException::forbidden()` for 403, `ValidationException` for fields, Arabic messages, `audit` middleware, Pint, fixed query counts on lists.

## Decisions this plan makes (R1–R12; they go to the spec's §17 in Task 8)

- **R1 — Who reads reports.** المدير العام and HR's manager: everyone. A manager: those they are over, by the rule that opens an evaluation (`EntryPeople::over()` on the unit at closing). `performance.reports.view`: its scope, on the unit at closing (on the board, the current unit). The administrator's bypass reads everything, as it opens screens. Anyone reaching nobody: **403** «لا يمكنك الاطلاع على تقارير الأداء.».
- **R2 — The reader's own evaluation is left out of every row and every total.** An average with oneself in it, beside the others' rows one already reads, gives one's own result away. So two readers may see different totals for one unit.
- **R3 — Three kinds of row.** *Issued*: a version stands; it is read from that version's snapshot. *Not issued*: closed as not issued, or reopened with no version standing; with its reason (the last closing's, when reopened). *Pending*: on the route with nothing approved yet; counted, never shown.
- **R4 — A period is a year, and optionally one quarter.** With no quarter the year is read: each person's annual result (§11.5), and a unit's year figure is the average of its members' annual results.
- **R5 — A criterion's figure** is its final score as the result reads it: 02 the average of its two sides, «غير متاح» left out. Averages of scores have two decimals; results and annual results one.
- **R6 — The individual report shows scores, not reasons.** The reasons stay in the evaluation itself (§23.12), which the same managers open.
- **R7 — The attendance and tasks reports read the figures kept with the version**, not attendance or tasks today: the same numbers the result was built on. `scheduled_days`, `leave_days`, criterion 01's `absences`, `late`, `early`, `missing_checkouts`, criterion 03's `counted`, `on_time`, `late`, `not_done`.
- **R8 — Top performers** are those in band ممتاز for the quarter, or by their annual result for a year, best first.
- **R9 — Unit indicators** list each unit with someone reached in it or under it: the unit's own people and its whole subtree side by side, with `parent_id`, so a screen draws the tree. A dissolved unit is listed by its name.
- **R10 — The board** is one month, not after this one: everyone employed any day of it, each counted over their own days only (no absence before their hire or after their last day), placed by today's unit (a manager in the unit they manage). Attendance as criterion 01 counts it, and `leave_days`; tasks as criterion 03 counts them, and `upcoming`. Nothing proposed, nothing scored.
- **R11 — Filters.** `department_id` takes the unit and its subtree by today's tree; `employee_id` one person. A filter only narrows the reach.
- **R12 — Not paginated, not exported**: a report is a computed object, as attendance's are, with its totals over every row.

## Review Focus

- **A reader reaching their own evaluation through a report** — a row, a count, a unit's average, the company's figure, the annual result, the board. Expected: absent everywhere, as from lists (R2). Task 1: `test_nobody_reaches_their_own`; Task 4: `test_totals_leave_the_reader_out`.
- **A reopened or withdrawn result**: the version that stands is read while it is worked on again; one withdrawn reads as not issued; one never approved is pending and shown nowhere. Task 2: `test_rows_follow_the_version_that_stands`.
- **People who moved**: a quarter's report places someone by their unit at its closing, even after a transfer or the unit's dissolution; the board by today's unit. Task 4: `test_a_quarter_keeps_its_units`; Task 7: `test_the_board_places_by_todays_unit`.
- **A successor manager or a manager's subordinate** reading their manager's figures through a report. Expected: as with opening it, never. Task 1: `test_a_successor_reaches_nothing_of_the_one_before`.
- **A hire or a leaver mid-month on the board**: the days outside their employment are not absences. Task 7: `test_the_board_counts_only_their_own_days`.

---

### Task 1: Who reads reports

**Files:**
- Create: `app/Modules/Performance/Services/Reports/ReportReach.php`
- Modify: `database/seeders/PermissionSeeder.php` (`performance.reports.view`, label «الاطلاع على تقارير الأداء»), `tests/Feature/Auth/PermissionSeederTest.php`
- Test: `tests/Feature/Performance/ReportReachTest.php`

**Interfaces:**
- Consumes: `EntryPeople::over(Builder, ?Employee): Builder`, `ManagersToday::under(Builder<Employee>, ?Employee): void`, `EvaluationSteps::generalManagerId()`, `::hrManagerId()`, `AccessScope::for(User, string): RowScope`.
- Produces:
  - `ReportReach::PERMISSION = 'performance.reports.view'`, `ReportReach::CANNOT = 'لا يمكنك الاطلاع على تقارير الأداء.'`
  - `ReportReach::evaluations(User $user): Builder<PerformanceEvaluation>` — every evaluation the caller reaches, any status, never their own.
  - `ReportReach::employees(User $user): Builder<Employee>` — the board's people by today's unit, never themselves.
  - `ReportReach::assertAny(User $user): void` — 403 `CANNOT` unless the caller is المدير العام, HR's manager, manages a unit that is not the board's, or holds the permission (the bypass included).

- [ ] **Step 1: Write the failing tests** (fixture: `RouteFixtures`; a helper `reached(string $as): list<string>` naming the people of `evaluations()`)

```php
public function test_each_reads_those_they_are_over(): void
{
    $this->assertSame(['staff', 'staff2'], $this->reached('headA1'));
    $this->assertSame(['headA1', 'staff', 'staff2'], $this->reached('headA'));
    $this->assertSame(array_values(array_diff($this->everyone(), ['gm'])), $this->reached('gm'));
    $this->assertSame(array_values(array_diff($this->everyone(), ['gm', 'hrHead'])), $this->reached('hrHead'));
    $this->assertSame(['clerk1', 'clerk2'], $this->reached('headPerf'));
}

public function test_the_permission_widens_by_its_scope(): void
{
    $this->grant($this->user('clerk1'), ReportReach::PERMISSION, $this->units['a']);
    $this->assertSame(['headA', 'headA1', 'staff', 'staff2'], $this->reached('clerk1'));
}

public function test_nobody_reaches_their_own(): void
{
    $this->grant($this->user('headA1'), ReportReach::PERMISSION);
    $this->assertNotContains('headA1', $this->reached('headA1'));
    $this->assertNotContains('headA1', $this->boardOf('headA1'));
}

public function test_a_successor_reaches_nothing_of_the_one_before(): void
{
    // headA1 is promoted to A, staff takes A1 (SuccessionTest::promote()).
    $this->promote();
    $this->assertSame(['staff2'], $this->reached('staff'));
    $this->assertSame(['staff2'], $this->boardOf('staff'));
}

public function test_reaching_nobody_is_refused(): void
{
    $this->expectExceptionObject(PerformanceException::forbidden(ReportReach::CANNOT));
    app(ReportReach::class)->assertAny($this->user('staff'));
}

public function test_the_board_follows_todays_unit(): void
{
    $this->assertSame(['staff', 'staff2'], $this->boardOf('headA1'));
    Employee::findOrFail($this->people['staff']->id)->update(['department_id' => $this->units['b']->id]);
    $this->assertSame(['staff2'], $this->boardOf('headA1'));
    $this->assertSame(['staff'], $this->boardOf('headB'));
}
```

Move `promote()` from `SuccessionTest` into `RouteFixtures` so both use it.

- [ ] **Step 2: Run** `php artisan test tests/Feature/Performance/ReportReachTest.php` — Expected: FAIL, class `ReportReach` not found.
- [ ] **Step 3: Implement `ReportReach`**, the permission and its seeder test. `evaluations()`: everything but one's own for المدير العام, HR's manager and an unrestricted scope; otherwise `EntryPeople::over()` OR `department_id` in the scope's units. `employees()`: likewise with `ManagersToday::under()` and the current `department_id`; trashed employees included (a leaver is on the board of the month they left).
- [ ] **Step 4: Run** the test file and `tests/Feature/Auth/PermissionSeederTest.php` — Expected: PASS.

### Task 2: A report's rows, and the annual result

**Files:**
- Create: `app/Modules/Performance/Support/ReportPeriod.php`, `Support/ResultRow.php`, `Support/CriterionScores.php`, `Support/AnnualResult.php`, `Services/Reports/ResultRows.php`
- Test: `tests/Unit/Performance/AnnualResultTest.php`, `tests/Unit/Performance/CriterionScoresTest.php`, `tests/Feature/Performance/ResultRowsTest.php`

**Interfaces:**
- Consumes: `ReportReach::evaluations()`; `PerformanceEvaluation::standing()`, `scopeConcluded()`; the snapshot shape of `EvaluationDetail::of()`.
- Produces:
  - `final readonly class ReportPeriod(int $year, ?int $quarter)` with `quarters(): list<Quarter>` and `label(): string` («الربع الأول 2027» or «2027»).
  - `final readonly class ResultRow` — `int $evaluationId`, `Employee $employee`, `?Department $unit` (at closing, trashed included), `?Department $division`, `Quarter $quarter`, `string $state` (`ResultRow::ISSUED|NOT_ISSUED|PENDING`), `?float $result`, `?Band $band`, `array<int, ?float> $criteria`, `?array $attendance` (`scheduled_days, leave_days, absences, late, early, missing_checkouts`), `?array $tasks` (`counted, on_time, late, not_done`), `?string $trainingNeed`, `?NotIssuedReason $notIssuedReason`.
  - `CriterionScores::of(array $snapshot): array<int, ?float>` — criterion number → final score.
  - `AnnualResult::of(list<float> $results): ?array{result: string, band: int, band_label: string, quarters: int}`.
  - `ResultRows::for(User $user, ReportPeriod $period, array $filters): Collection<int, ResultRow>` — `department_id` (subtree), `employee_id`; ordered by quarter, division, unit, employee.

- [ ] **Step 1: Write the failing tests**

```php
// AnnualResultTest
public function test_the_average_of_the_quarters_out(): void
{
    $this->assertSame(['result' => '86.3', 'band' => 2, 'band_label' => 'جيد جداً', 'quarters' => 3], AnnualResult::of([80.0, 89.0, 90.0]));
    $this->assertSame('90.0', AnnualResult::of([89.95, 90.05])['result']);
    $this->assertNull(AnnualResult::of([]));
}

// CriterionScoresTest — a snapshot built by hand in EvaluationDetail::of()'s shape
public function test_a_criterion_reads_as_the_result_reads_it(): void
{
    $this->assertSame([1 => 4.0, 2 => 3.5, 3 => 5.0, 8 => null], CriterionScores::of($this->snapshot([
        1 => ['hr' => 4], 2 => ['manager' => 3, 'hr' => 4], 3 => ['manager' => 5], 8 => ['manager' => 'n/a'],
    ])));
    $this->assertSame([2 => 4.0], CriterionScores::of($this->snapshot([2 => ['manager' => 'n/a', 'hr' => 4]])));
}

// ResultRowsTest (RouteFixtures)
public function test_rows_follow_the_version_that_stands(): void
{
    $this->publish('staff');                       // 80.0
    $this->publish('staff2', result: 40.0);
    $this->reopen('staff');                        // worked on again: 80.0 still stands
    $this->closeNotIssued('staff2');               // withdrawn by المدير العام's batch
    $rows = $this->rowsOf('headA1');
    $this->assertSame([['staff', 'issued', 80.0], ['staff2', 'not_issued', null]], $this->summary($rows));
    $this->assertSame(NotIssuedReason::NotEnoughCriteria, $rows[1]->notIssuedReason);
    $this->assertSame([['headA1', 'pending', null]], $this->summary($this->rowsOf('headA', only: 'headA1')));
}

public function test_a_row_reads_the_snapshot_not_the_tables(): void
{
    $this->publish('staff');
    $this->evaluationOf('staff')->scores()->update(['score' => 1]);
    $row = $this->rowsOf('headA1')[0];
    $this->assertSame([80.0, 4.0], [$row->result, $row->criteria[4]]);
    $this->assertSame(['scheduled_days', 'leave_days', 'absences', 'late', 'early', 'missing_checkouts'], array_keys($row->attendance));
}

public function test_rows_cost_the_same_for_two_and_for_eight(): void { /* count queries with DB::listen; equal */ }
```

- [ ] **Step 2: Run** the three files — Expected: FAIL, classes not found.
- [ ] **Step 3: Implement.** `AnnualResult` rounds half up in tenths as `EvaluationResult` does, `Band::of()` on the rounded value. `ResultRows` reads the reached evaluations of the period's cycles in one query with `currentVersion`, `employee` (trashed), `department`, `division`, `cycle`; a NOT_ISSUED row's reason when reopened is the `data.reason` of its last `NotIssued` event, read in one query for all.
- [ ] **Step 4: Run** — Expected: PASS.

### Task 3: The reports endpoint; the individual report and the one between periods

**Files:**
- Create: `Services/Reports/PerformanceReports.php`, `Controllers/ReportController.php`, `Requests/ReportRequest.php`
- Modify: `app/Modules/Performance/routes.php` (`GET /reports/{report}`, `whereIn` the eight names, name `reports.show`)
- Test: `tests/Feature/Performance/ReportTest.php`

**Interfaces:**
- Consumes: `ResultRows::for()`, `AnnualResult::of()`, `ReportReach::assertAny()`.
- Produces: `PerformanceReports::REPORTS = ['individual', 'periods', 'units', 'company', 'top', 'attendance', 'tasks', 'training']`; `PerformanceReports::run(string $report, User $user, array $input): array`. Every answer starts `{report, period: {year, quarter, label}}` (`periods`: `{from_year, to_year}`).

Request rules: `year` required 2000–2100 (not for `periods`); `quarter` 1–4; `department_id`, `employee_id` existing ids (trashed included); `individual` requires `employee_id`; `periods` takes `from_year`, `to_year` (≤ 5 years) and exactly one of `employee_id`, `department_id`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_individual_report(): void
{
    $this->publish('staff'); $this->secondQuarter(['staff' => 3]);           // Q2 2027: 60.0
    $this->report('headA1', 'individual', ['employee_id' => $this->id('staff'), 'year' => 2027])->assertOk()
        ->assertJsonPath('data.employee.id', $this->id('staff'))
        ->assertJsonPath('data.quarters.0', ['quarter' => 1, 'label' => 'الربع الأول 2027', 'state' => 'issued', 'result' => '80.0', 'band' => 2,
            'unit' => ['id' => $this->units['a1']->id, 'name' => 'وحدة A1'], 'criteria' => [/* 8 numbers */], 'attendance' => [/* R7 */], 'tasks' => [/* R7 */], 'training_need' => null])
        ->assertJsonPath('data.quarters.1.result', '60.0')
        ->assertJsonPath('data.annual', ['result' => '70.0', 'band' => 3, 'band_label' => 'جيد', 'quarters' => 2]);
    $this->assertStringNotContainsString('سبب الدرجة', $this->report('headA1', 'individual', ['employee_id' => $this->id('staff'), 'year' => 2027])->getContent());
}

public function test_someone_out_of_reach_or_oneself_is_refused(): void
{
    $this->publish('headA1');
    $this->report('headA1', 'individual', ['employee_id' => $this->id('headA1'), 'year' => 2027])->assertForbidden();
    $this->report('headB', 'individual', ['employee_id' => $this->id('staff'), 'year' => 2027])->assertForbidden();
    $this->report('staff', 'company', ['year' => 2027])->assertForbidden()->assertJsonPath('message', 'لا يمكنك الاطلاع على تقارير الأداء.');
}

public function test_between_periods(): void
{
    // staff 80 then 60; staff2 100 then 80
    $this->report('headA1', 'periods', ['department_id' => $this->units['a1']->id, 'from_year' => 2027, 'to_year' => 2027])->assertOk()
        ->assertJsonPath('data.quarters', [['year' => 2027, 'quarter' => 1, 'issued' => 2, 'average' => '90.0'], ['year' => 2027, 'quarter' => 2, 'issued' => 2, 'average' => '70.0']])
        ->assertJsonPath('data.years', [['year' => 2027, 'people' => 2, 'average' => '80.0']]);
}

public function test_reports_are_validated(): void
{
    $this->report('gm', 'individual', ['year' => 2027])->assertUnprocessable()->assertJsonValidationErrors(['employee_id']);
    $this->report('gm', 'periods', ['employee_id' => 1, 'department_id' => 1, 'from_year' => 2020, 'to_year' => 2027])->assertUnprocessable()->assertJsonValidationErrors(['to_year', 'department_id']);
    $this->getJson('/api/performance/reports/salaries?year=2027')->assertNotFound();
}
```

`secondQuarter(array $scores)` (in `RouteFixtures`): today 2027-07-03, start a 2027 Q2 cycle, publish the named people with those scores, back to 2027-07-03.

- [ ] **Step 2: Run** `php artisan test tests/Feature/Performance/ReportTest.php` — Expected: FAIL (404 on the route).
- [ ] **Step 3: Implement** the request, controller, route and the two reports. A unit's year average is of its members' annual results (R4).
- [ ] **Step 4: Run** — Expected: PASS.

### Task 4: Unit indicators, the company, top performers

**Files:** Modify `Services/Reports/PerformanceReports.php`; Create `Support/ResultSummary.php`; Test `tests/Feature/Performance/ReportTest.php`.

**Interfaces:**
- Produces: `ResultSummary::of(Collection<int, ResultRow> $rows): array{evaluated: int, issued: int, pending: int, not_issued: array<int, int>, average: ?string, bands: array<int, int>, criteria: array<int, ?string>}` — `not_issued` by reason value, `bands` all five keys, `criteria` all eight (two decimals, R5). With no quarter, `average` and `bands` are of the members' annual results (R4).

- [ ] **Step 1: Write the failing tests**

```php
public function test_unit_indicators(): void
{
    $this->publish('staff'); $this->publish('staff2', 5); $this->publish('headA1', 3);
    $units = collect($this->report('headA', 'units', ['year' => 2027, 'quarter' => 1])->assertOk()->json('data.units'))->keyBy('unit.id');
    $this->assertSame(['evaluated' => 3, 'issued' => 3, 'average' => '80.0'], Arr::only($units[$this->units['a1']->id]['own'], ['evaluated', 'issued', 'average']));
    $this->assertSame([$this->units['a']->id, 3], [$units[$this->units['a1']->id]['unit']['parent_id'], $units[$this->units['a']->id]['subtree']['issued']]);
    $this->assertSame([1 => 1, 2 => 1, 3 => 1, 4 => 0, 5 => 0], $units[$this->units['a']->id]['subtree']['bands']);
}

public function test_totals_leave_the_reader_out(): void
{
    $this->publish('hrHead'); $this->publish('clerk1', 5);
    $this->assertSame(1, $this->report('hrHead', 'company', ['year' => 2027, 'quarter' => 1])->json('data.totals.issued'));
    $this->assertSame(2, $this->report('gm', 'company', ['year' => 2027, 'quarter' => 1])->json('data.totals.issued'));
}

public function test_the_company(): void
{
    // two published, one not issued for too few days, the rest pending
    $this->report('gm', 'company', ['year' => 2027, 'quarter' => 1])->assertOk()
        ->assertJsonPath('data.totals.not_issued', ['3' => 1])
        ->assertJsonPath('data.reasons.0', ['value' => 3, 'label' => 'أيام العمل أقل من الحد الأدنى', 'count' => 1])
        ->assertJsonCount(4, 'data.divisions');   // A, B, HR, and the root's own staff
}

public function test_top_performers(): void
{
    // staff2 95 then 92; staff 91 then 70
    $this->report('gm', 'top', ['year' => 2027, 'quarter' => 1])->assertJsonPath('data.people.*.employee.id', [$this->id('staff2'), $this->id('staff')]);
    $this->report('gm', 'top', ['year' => 2027])->assertJsonPath('data.people', [[/* staff2 */ 'result' => '93.5', 'quarters' => 2, '…']]);
}

public function test_a_quarter_keeps_its_units(): void
{
    $this->publish('staff');
    Employee::findOrFail($this->id('staff'))->update(['department_id' => $this->units['b']->id]);
    $this->units['a1']->delete();
    $this->assertSame([[$this->units['a1']->id, 'وحدة A1', 1]], $this->ownIssued($this->report('gm', 'units', ['year' => 2027, 'quarter' => 1])));
}
```

- [ ] **Step 2: Run** — Expected: FAIL on the three new reports, which answer nothing yet.
- [ ] **Step 3: Implement** `ResultSummary` and the three reports. `units`: a row for every unit with a reached row in its subtree (R9), ordered by level then name; `company`: `totals`, `reasons` (each reason with its label and count), `divisions` (one `ResultSummary` each, by the إدارة at closing); `top`: issued rows in band ممتاز, or annual results in it, by result descending then name.
- [ ] **Step 4: Run** — Expected: PASS.

### Task 5: Attendance, tasks planned and done, training needs

**Files:** Modify `Services/Reports/PerformanceReports.php`; Test `tests/Feature/Performance/ReportTest.php`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_attendance_as_the_result_read_it(): void
{
    $this->attend($this->people['staff'], except: ['2027-01-04', '2027-01-05']);
    $this->publish('staff');
    $this->attendDuty($this->people['staff'], '2027-03-01');                 // a later record changes nothing
    $this->report('headA1', 'attendance', ['year' => 2027, 'quarter' => 1])->assertOk()
        ->assertJsonPath('data.people.0.attendance', ['scheduled_days' => 77, 'leave_days' => 0, 'absences' => 2, 'late' => 0, 'early' => 0, 'missing_checkouts' => 0])
        ->assertJsonPath('data.units.0.attendance.absences', 2)
        ->assertJsonPath('data.totals.absences', 2);
}

public function test_tasks_planned_and_done(): void
{
    $this->tasksOnTime($this->people['staff'], 4);
    $this->publish('staff');
    $this->report('headA1', 'tasks', ['year' => 2027, 'quarter' => 1])->assertOk()
        ->assertJsonPath('data.people.0.tasks', ['counted' => 4, 'on_time' => 4, 'late' => 0, 'not_done' => 0, 'on_time_rate' => 100.0]);
}

public function test_training_needs(): void
{
    // staff's manager's part says «دورة في الأرشفة»; staff2's says nothing
    $this->report('headA', 'training', ['year' => 2027, 'quarter' => 1])->assertOk()
        ->assertJsonPath('data.units.0.people', [['employee' => [/* staff */], 'quarter' => 1, 'training_need' => 'دورة في الأرشفة']]);
}
```

- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.** Each answers `people` (one row a person, a year summed over its quarters), `units` (by unit at closing) and `totals`; `on_time_rate` is `TaskPerformance::ratio()` as a percentage with one decimal. Training lists only non-empty texts, by unit, a person once per quarter.
- [ ] **Step 4: Run** — Expected: PASS. Then `php artisan test tests/Feature/Performance` — Expected: PASS.

### Task 6: The reports' cost

**Files:** Test `tests/Feature/Performance/ReportTest.php`; Modify whatever the test shows.

- [ ] **Step 1: Write the failing test** `test_each_report_costs_the_same_for_three_and_for_nine`: for each of the eight, the count of queries with three published people equals the count with nine.
- [ ] **Step 2: Run** — Expected: PASS or FAIL naming the report; fix any loop that queries.
- [ ] **Step 3: Run** `php artisan test tests/Feature/Performance/ReportTest.php` — Expected: PASS.

### Task 7: The monthly board

**Files:**
- Create: `Services/Reports/MonthlyBoard.php`, `Controllers/MonthlyBoardController.php`, `Requests/MonthlyBoardRequest.php`
- Modify: `Services/QuarterDays.php` (a public `between()`), `routes.php` (`GET /monthly`, name `monthly`)
- Test: `tests/Feature/Performance/MonthlyBoardTest.php`

**Interfaces:**
- Consumes: `ReportReach::employees()`, `ReportReach::assertAny()`, `TaskPerformance::summarise()`, `UnitManagers::unitsOfAll()`.
- Produces:
  - `QuarterDays::between(Collection<int, Employee> $employees, array<int, array{string, string}> $spans): array<int, array{figures: AttendanceFigures, scheduled: int, leave: int}>` — each over their own span, read in the chunks `days()` already uses.
  - `MonthlyBoard::for(User $user, string $month, array $filters): array{month: string, counted_to: ?string, people: list<array>, totals: array}`; `month` is `YYYY-MM`, not after this one: **422** «لا تُعرض لوحة شهر لم يبدأ.».

Row: `{employee, unit, from, to, attendance: {scheduled_days, leave_days, absences, late, early, missing_checkouts}, tasks: {counted, on_time, late, not_done, upcoming}}` — no score, no proposal.

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_board_shows_figures_and_no_score(): void
{
    $this->attend($this->people['staff'], except: ['2027-03-02'], from: '2027-03-01', to: '2027-03-31');
    $this->board('headA1', '2027-03')->assertOk()
        ->assertJsonPath('data.people.0.attendance.absences', 1)
        ->assertJsonMissingPath('data.people.0.score');
    $this->assertStringNotContainsString('proposed', $this->board('headA1', '2027-03')->getContent());
}

public function test_the_board_counts_only_their_own_days(): void
{
    $hired = $this->people['late'] = $this->person($this->units['a1'], ['hire_date' => '2027-03-20']);
    $gone = $this->people['gone'] = $this->person($this->units['a1'], ['termination_date' => '2027-03-10', 'status' => EmployeeStatus::Terminated]);
    $this->assertSame([['late', '2027-03-20', '2027-03-31', 11], ['gone', '2027-03-01', '2027-03-10', 9]], $this->spans($this->board('headA1', '2027-03')));
}

public function test_the_board_places_by_todays_unit(): void { /* staff moved to B: on headB's board, not headA1's; headB filed in BOD is on gm's under B */ }

public function test_this_month_counts_the_days_so_far(): void { /* today 2027-04-03: counted_to 2027-04-03, no absence after it; 2027-05 → 422 */ }

public function test_the_board_costs_the_same_for_two_and_for_eight(): void { /* queries equal */ }
```

- [ ] **Step 2: Run** `php artisan test tests/Feature/Performance/MonthlyBoardTest.php` — Expected: FAIL.
- [ ] **Step 3: Implement.** Spans are clipped by hire and termination dates and by today. Tasks over the same span, grouped by span as `ProposedScores::tasks()` does.
- [ ] **Step 4: Run** — Expected: PASS.

### Task 8: Documentation, and the whole suite

**Files:** `docs/API_DOCUMENTATION.md` (§2 the permission; §10 quick reference; new §23.18 reports, §23.19 the monthly board), `postman/Alraqi-ERP.postman_collection.json` (folder «Performance - reports»: the eight reports and the board), `docs/manual-test-scenarios/performance-reports.md`, `docs/START_HERE.md` (piece 4 built; deploy: `PermissionSeeder`, give `performance.reports.view`), spec §17 «Piece 4» with R1–R12.

- [ ] **Step 1:** Write the docs from the tests' answers; check the Postman JSON parses and its diff is insertions only.
- [ ] **Step 2: Run** `php artisan test` (the whole backend, ~5 minutes) and `vendor/bin/pint --test` — Expected: all pass, Pint passed.
- [ ] **Step 3:** One independent final review of the branch against this plan, the spec and the Review Focus; one fix pass, each fix with a test seen failing first; the suite again.
