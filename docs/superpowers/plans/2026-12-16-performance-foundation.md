# Performance foundation (piece 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR can classify warnings, set the evaluation's weights and rules by quarter, open a quarter's cycle, see what to settle first, and start entry. Starting entry creates one evaluation per person, with the right unit, evaluator and rules, or closes it at once as not issued, with the reason. Nobody scores anything yet (piece 2).

**Architecture:**
- **Warning types** are a small HR catalogue, built like leave types, in `app/Modules/HR`.
- **A new module, `app/Modules/Performance`**, holds templates, rules and cycles. A version of either takes effect from a quarter's first day and is found by date, as `shift_rules` are.
- **Who is evaluated is one service, `CyclePeople`**, used by both the readiness screen and the start, so the two cannot disagree. **Their days are another, `QuarterDays`**, which reads `AttendanceDays` and nothing below it.
- **`CycleStart`** is the only writer of evaluations in this piece: one transaction, under a lock on the cycle.

**Tech Stack:** Laravel 12, PHP 8.3, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-16-performance-evaluation-design.md`. This piece covers §6, §7, §11.7, the three permissions of §10 that something here enforces, and the matching rows of §12 and §14. Where this plan and the spec disagree the spec wins, **except** the decisions F1–F12 below; Task 7 writes those into the spec.

**Branch:** `performance-foundation`, cut from `tasks-dashboard-api` (commit `806ca94`). The tasks module is not on `main` yet.

## Global Constraints

- **Module and files.** `app/Modules/Performance`, routes under `/api/performance`, middleware `auth:sanctum` and `audit`. Migrations in `database/migrations/Performance/` (HR's in `database/migrations/HR/`), one per change, dated `2026_12_18_…` so they follow the tasks'.
- **Dates are company dates.** Today is `AttendanceCalendar::today()`, never `now()->toDateString()`. Compare stored dates with `whereDate` (SQLite holds a time beside them).
- **No second tree walk.** Who manages a person is `ManagementChain`; subtrees are `Department::subtreeIds()`; the general manager is `UnitManagers::generalManager()`.
- **Refusals** are Arabic `PerformanceException`s: 422 for the wrong state, 403 for the wrong person. Copy every message in this plan exactly.
- **Migrations must run on MySQL too**: no SQLite-only SQL, index names under 64 characters.
- **Never touch the owner's database**, and never `migrate:fresh`. Never run two test runs at once.
- **No commits.** The owner commits (standing rule). Each task ends with a checkpoint: its tests pass, Pint is clean, nothing is staged.

**Three new permissions**, seeded into no role and company-wide only (not in `PermissionReach`): `performance.templates.manage` «إدارة قوالب التقييم وقواعده», `performance.cycles.manage` «إدارة دورات التقييم», `hr.warning_types.manage` «إدارة أنواع الإنذارات».

## Decisions this plan takes that the spec leaves open

| # | Decision | Task |
|---|---|---|
| F1 | **A warning still accepts free text until the dashboard's form has the list** (piece 5). A POST needs `warning_type_id` or `type`. With an id, `type` is filled with the type's name at that moment, so every existing reader keeps working. Without one, the warning is unclassified and shows in the readiness list. Piece 5 makes the id compulsory | 1 |
| F2 | **Deleting a warning type that was used** deactivates it instead, as leave types do. An inactive type cannot be chosen for a new warning; a warning already carrying it may be edited and keep it | 1 |
| F3 | **A version's quarter is stored as that quarter's first day**, `effective_from` (a date, unique per template, unique for rules). The seeded versions, and a new template's first, hold from 2000-01-01 | 3 |
| F4 | **What may still change.** A version with `effective_from = D` may be created, edited or deleted only if **no cycle starting on or after D has started entry**. The version from 2000-01-01 is edited under the same rule and never deleted | 3 |
| F5 | **Deleting a template**: refused for the default one and for one with an evaluation. Its job titles fall back to the default | 3, 6 |
| F6 | **A person's unit** is, in order: (1) the unit they manage now, if their posting on their last day in the quarter is still their current one; (2) that posting's unit; (3) the employee's own `department_id`, when no posting covers the day. A transfer after the quarter's end therefore changes nothing | 4 |
| F7 | **Left the company.** The last day is `termination_date`. Someone deleted or منتهي الخدمة **without** a date is not in the cycle: deletion is also how HR corrects a wrong number, so it proves no departure. A منتهي الخدمة without a date appears in the readiness list | 4 |
| F8 | **The share is compared in whole numbers**: `(scheduled − leave) × days employed × 100 ≥ minimum × scheduled × days in the quarter`. The stored `work_share` is the percentage to two decimals, for display | 5 |
| F9 | **One reason per evaluation not issued**, the first that applies: suspended, no manager, not enough days | 6 |
| F10 | **Readiness also warns of two vacant posts**: المدير العام (nobody could approve) and HR's manager. Like everything there, it does not block | 5 |
| F11 | **Extensions only lengthen.** A division's deadline is the latest of the cycle's own and every extension for it or for all | 6 |
| F12 | **Nothing is notified in this piece.** `performance.entry_started` arrives with piece 2, when there is something to open. The other three permissions of §10 are seeded with the pieces that enforce them | — |

## Review Focus

The conditions most likely to hurt a person if they ship wrong. Each has its test in the task named:

- **A division's manager filed under مجلس الإدارة** is evaluated by المدير العام and counted in their own division, exactly like one filed in it. Task 4: `test_a_division_manager_filed_under_the_board_counts_with_their_division`.
- **Someone hired during the quarter** is not judged on days before they were hired. Task 5: `test_days_before_the_hire_date_are_not_read`.
- **Someone transferred after the quarter ended** but before entry starts is evaluated in the unit they worked in. Task 4: `test_a_transfer_after_the_quarter_changes_nothing`.
- **Two people press «بدء التقييم»**, or one presses twice: one set of evaluations, the second refused. Task 6: `test_starting_twice_creates_one_set`.
- **HR corrects weights after a cycle started**: that cycle's evaluations keep theirs. Task 6: `test_a_started_cycle_keeps_its_versions`.

---

### Task 1: Warning types

**Files:**
- Create: `database/migrations/HR/2026_12_18_100000_create_warning_types_table.php`
- Create: `database/migrations/HR/2026_12_18_100100_add_warning_type_id_to_employee_warnings_table.php`
- Create: `app/Modules/HR/Enums/WarningCriterion.php`, `app/Modules/HR/Models/WarningType.php`, `app/Modules/HR/Requests/WarningTypeRequest.php`, `app/Modules/HR/Resources/WarningTypeResource.php`, `app/Modules/HR/Controllers/WarningTypeController.php`
- Modify: `EmployeeWarning.php`, `EmployeeWarningRequest.php`, `EmployeeWarningResource.php`, `EmployeeWarningService.php` and `routes.php` in `app/Modules/HR`; `app/Providers/AppServiceProvider.php` (morph alias `warning_type`); `database/seeders/PermissionSeeder.php`; `tests/Feature/Auth/PermissionSeederTest.php`
- Test: `tests/Feature/HR/WarningTypeTest.php`

**Interfaces:**
- Produces:
  - `enum WarningCriterion: int { Attendance = 1; Conduct = 2; Safety = 3; }` with `label()`: «الدوام», «السلوك», «السلامة».
  - `WarningType`: `name` string(100), `criterion` (cast), `is_active` bool default true; soft deletes, `HasAuditLog`; `warnings(): HasMany`.
  - `employee_warnings.warning_type_id`: nullable FK, `nullOnDelete`. `EmployeeWarning::warningType(): BelongsTo`, trashed types included.
  - Routes, declared ahead of `employees/{employee}`: `GET /api/hr/warning-types` (any signed-in user; `?active=1` narrows; a bare list ordered by id); `POST`, `PATCH /{warningType}`, `DELETE /{warningType}` under `permission:hr.warning_types.manage`.
  - A warning's JSON gains `warning_type_id` and `warning_type: {id, name, criterion, criterion_label} | null`.

- [ ] **Step 1: Write the failing tests.**

```php
public function test_hr_manages_the_types(): void
{
    // With hr.warning_types.manage: POST {name:'تأخر متكرر', criterion:1} → 201, data.criterion_label 'الدوام';
    // PATCH {name:'تأخر'} → 200; a second live type with the same name → 422 on name;
    // criterion 9 → 422. Without the permission every write → 403, GET → 200.
}
public function test_a_warning_takes_a_type_and_keeps_its_name(): void
{
    // POST warning {warning_type_id, issued_on} → data.type === the type's name, warning_type.criterion 2.
    // Rename the type → the warning's `type` is unchanged; warning_type.name is the new one.
}
public function test_free_text_is_still_accepted_and_is_unclassified(): void
{
    // POST {type:'مخالفة', issued_on} → 201, warning_type null.
    // POST {issued_on} alone → 422 on warning_type_id, 'نوع الإنذار مطلوب.'
}
public function test_an_old_warning_is_classified_and_keeps_its_text(): void
{
    // A warning with type 'قديم'; PATCH {warning_type_id} → type 'قديم', warning_type.id set.
}
public function test_a_used_type_is_deactivated_not_deleted(): void
{
    // DELETE unused → gone. DELETE used → 200, is_active false, the warning still shows it.
    // POST a warning with the inactive type → 422 'نوع الإنذار موقوف.'
    // PATCH notes of the warning that carries it, sending the same warning_type_id → 200.
}
```

- [ ] **Step 2: Run them to see them fail.** Run: `php artisan test --filter=WarningTypeTest`. Expected: FAIL, 404 on `/api/hr/warning-types`.
- [ ] **Step 3: Implement.** Messages: «تم إنشاء نوع الإنذار.», «تم تعديل نوع الإنذار.», «تم حذف نوع الإنذار.», «نوع الإنذار مستخدم، فتم إيقافه بدلاً من حذفه.», «يوجد نوع إنذار بهذا الاسم.». `type` is filled from the type's name in `EmployeeWarningService::create()` only.
- [ ] **Step 4: Seed the permission** in module `hr`; `PermissionSeederTest::TOTAL` becomes 53 with the name in the sorted list.
- [ ] **Step 5: Run.** Run: `php artisan test --filter="WarningTypeTest|EmployeeWarningTest|PermissionSeederTest|EmployeeScopeTest"`. Expected: PASS, with `EmployeeWarningTest` unedited.
- [ ] **Step 6: Checkpoint.** `vendor/bin/pint --dirty` clean; nothing staged.

---

### Task 2: Quarters and cycles

**Files:**
- Create: `database/migrations/Performance/2026_12_18_110000_create_performance_cycles_table.php` (with `performance_cycle_units`)
- Create in `app/Modules/Performance`: `routes.php`, `Support/Quarter.php`, `Enums/CycleStatus.php`, `Models/PerformanceCycle.php`, `Exceptions/PerformanceException.php` (shaped as `TaskException`), `Requests/StoreCycleRequest.php`, `Requests/UpdateCycleRequest.php`, `Resources/CycleResource.php`, `Controllers/CycleController.php`
- Create: `config/performance.php` with one key, `board_unit_code` => `env('PERFORMANCE_BOARD_UNIT_CODE', 'BOD')`
- Modify: `AppServiceProvider.php` (alias `performance_cycle`), `PermissionSeeder.php`, `PermissionSeederTest.php` (54)
- Create: `tests/Feature/Performance/Concerns/PerformanceFixtures.php`
- Test: `tests/Unit/Performance/QuarterTest.php`, `tests/Feature/Performance/CycleTest.php`

**Interfaces:**
- Produces:
  - `final readonly class Quarter`: `__construct(public int $year, public int $number)` (number 1–4, else `InvalidArgumentException`); `static of(string $date): self`; `startsOn(): string`; `endsOn(): string`; `days(): int`; `previous(): self`; `label(): string` → «الربع الأول 2027» (الأول، الثاني، الثالث، الرابع).
  - `enum CycleStatus: int { Open = 1; Entry = 2; Completed = 3; }`, labels «مفتوحة», «إدخال التقييمات», «مكتملة».
  - `PerformanceCycle`: `year`, `quarter`, `starts_on` (unique), `ends_on`, `status`, `entry_started_at` null, `entry_due_on` null, `created_by`; `HasAuditLog`; `units(): BelongsToMany` of departments; `quarter(): Quarter` as a method named `period(): Quarter` (the column owns the name).
  - Routes under `permission:performance.cycles.manage`: `GET /cycles` (paginated, newest quarter first), `POST /cycles {year, quarter, department_ids?: int[]}`, `GET|PATCH|DELETE /cycles/{cycle}`. PATCH takes `department_ids` only.
  - The fixture trait, used by every later task. **Today is Saturday 2027-04-03, 09:00**; the quarter is Q1 2027. `SchedulingSeeder` gives everyone the office week (Saturday–Thursday). Everyone is hired 2020-01-01 with an active account:

```php
// GA root (gm) ── A  division (headA) ── A1 section (headA1): staff, staff2
//              ├─ B  division, managed by headB, who is FILED IN BOD
//              ├─ HR division (hrHead) ── HR-PERF section (headPerf): clerk1, clerk2
//              └─ BOD division-level unit, no manager
protected function setUpPerformance(): void;
protected function person(Department $unit, array $attributes = []): Employee;   // hire_date 2020-01-01 unless given
protected function accountOf(Employee $employee): User;
protected function makeGuard(Employee $employee, string $cycleStart = '2027-01-01'): void;  // ScheduleAssigner, GUARD, from 2027-01-01
protected function cycle(array $units = [], int $year = 2027, int $quarter = 1): PerformanceCycle;
```

- [ ] **Step 1: Write the failing tests.**

```php
// QuarterTest
public function test_a_quarter_knows_its_days(): void
{
    // new Quarter(2027, 1): '2027-01-01', '2027-03-31', 90. (2028, 1)->days() === 91.
    // of('2027-03-31') equals (2027, 1); of('2027-04-01') equals (2027, 2).
    // (2027, 1)->previous() equals (2026, 4). label 'الربع الأول 2027'.
}
// CycleTest
public function test_hr_opens_a_cycle_for_a_quarter(): void
{
    // POST {year:2027, quarter:1} → 201; starts_on 2027-01-01, ends_on 2027-03-31, status 1, units [].
    // The same again → 422 on quarter: 'توجد دورة لهذا الربع.'
    // quarter 5, year 2025 → 422.
}
public function test_a_cycle_may_cover_chosen_units_until_entry_starts(): void
{
    // POST with department_ids [A]; PATCH [A, B] → units A, B; PATCH [] → whole company.
    // With status Entry: PATCH and DELETE → 422 'بدأ إدخال هذه الدورة، فلا تُعدَّل ولا تُحذف.'
    // An id that is no live unit → 422.
}
public function test_cycles_need_the_permission(): void  // every route → 403 without it
```

- [ ] **Step 2: Run them to see them fail.** Run: `php artisan test --filter="QuarterTest|CycleTest"`. Expected: FAIL, class `Quarter` not found.
- [ ] **Step 3: Implement.** Year 2026–2100. A future quarter may be opened. Messages: «تم فتح الدورة.», «تم تعديل الدورة.», «تم حذف الدورة.».
- [ ] **Step 4: Run.** Same command plus `PermissionSeederTest`. Expected: PASS.
- [ ] **Step 5: Checkpoint.** Pint clean; nothing staged.

---

### Task 3: Templates and rules, by quarter

**Files:**
- Create: `database/migrations/Performance/2026_12_18_120000_create_performance_templates_tables.php` (templates, job titles, versions), `…_120100_create_performance_rule_versions_table.php`, `…_120200_seed_the_default_template_and_rules.php`
- Create in `app/Modules/Performance`: `Enums/Criterion.php`, `Support/Weights.php`, `Support/PerformanceRules.php`, `Models/{PerformanceTemplate,PerformanceTemplateVersion,PerformanceRuleVersion}.php`, `Services/PerformanceVersions.php`, `Requests/{TemplateRequest,TemplateVersionRequest,RuleVersionRequest}.php`, `Resources/{TemplateResource,RuleVersionResource}.php`, `Controllers/{TemplateController,TemplateVersionController,RuleController}.php`
- Modify: module `routes.php`, `AppServiceProvider.php` (aliases `performance_template`, `performance_template_version`, `performance_rule_version`), `PermissionSeeder.php`, `PermissionSeederTest.php` (55)
- Test: `tests/Feature/Performance/TemplateTest.php`, `tests/Feature/Performance/RuleVersionTest.php`

**Interfaces:**
- Consumes: `Quarter`, `PerformanceCycle` (Task 2).
- Produces:
  - `enum Criterion: int`, cases 1–8 `Attendance, Conduct, Tasks, Quality, Competencies, HumanResources, Cooperation, Safety`; `code()` → `'01'`…`'08'`; `label()` as the spec's §5.1.
  - `Weights`: `const DEFAULT = [1=>15, 2=>10, 3=>30, 4=>15, 5=>10, 6=>5, 7=>5, 8=>10]`; `static violation(array $weights): ?string`, null when the eight keys hold integers 0–100 summing to 100, else «مجموع الأوزان يجب أن يساوي 100.» or «أدخل وزن كل معيار من المعايير الثمانية.». Columns `weight_1`…`weight_8`, unsigned tinyint; `PerformanceTemplateVersion::weights(): array<int,int>`.
  - `final readonly class PerformanceRules`, `static defaults(): self`, `static fromArray(array): self`, `toArray(): array`:

```php
public array $absences;           // score → most absences allowed:  [5=>0, 4=>1, 3=>2, 2=>4]; more → 1
public array $lateness;           // score → most late or early:     [5=>2, 4=>5, 3=>9, 2=>15]; more → 1
public array $tasks;              // score → least percent on time:  [5=>95, 4=>85, 3=>70, 2=>50]; less → 1
public int $minDayShare;          // 60
public int $minWeightShare;       // 60
public int $entryDays;            // 10
public int $reviewDays;           // 5
public int $reviewRequestDays;    // 7
```

  - `PerformanceRuleVersion`: `effective_from` (unique), `rules` json cast to array, `created_by`; `rules(): PerformanceRules`.
  - `PerformanceVersions`: `templateVersionFor(?int $jobTitleId, Quarter $quarter): PerformanceTemplateVersion`; `ruleVersionFor(Quarter $quarter): PerformanceRuleVersion`; `assertOpen(string $effectiveFrom): void` (F4, throws «بدأ إدخال دورة تعتمد هذه القيم، فلا تُعدَّل. أضف نسخة تسري من ربع لاحق.»).
  - Routes under `permission:performance.templates.manage`: `GET|POST /templates`, `PATCH|DELETE /templates/{template}` (`name`, `job_title_ids`), `POST /templates/{template}/versions {year, quarter, weights}`, `PATCH|DELETE /templates/{template}/versions/{version}`, `GET|POST /rules`, `PATCH|DELETE /rules/{version}`. Lists include every version, with `current: bool` (in force today) and `editable: bool`.

- [ ] **Step 1: Write the failing tests.**

```php
// TemplateTest
public function test_the_default_template_is_there_after_migrating(): void
{
    // One template, is_default, «القالب العام», one version from 2000-01-01, weights() === Weights::DEFAULT.
}
public function test_weights_must_sum_to_100(): void
{
    // weight_3 29 → 422 'مجموع الأوزان يجب أن يساوي 100.'; a missing key → the other message;
    // 12.5 → 422. Weight 0 for criterion 8 with 25 for 4 → accepted.
}
public function test_a_version_holds_from_its_quarter(): void
{
    // Add weights B from Q2 2027. templateVersionFor(null, Q1 2027) → DEFAULT; Q2 and Q4 2027 → B.
}
public function test_a_job_title_takes_its_own_template(): void
{
    // Create 'مكتبي' {name, job_title_ids:[engineer], weights}: its first version is from 2000-01-01.
    // templateVersionFor(engineer, Q1) → its version; another title or null → the default's.
    // The same title on a second template → 422 'هذا المسمى في قالب آخر.'
    // Delete it → the engineer falls back to the default. Deleting the default → 422 'لا يُحذف القالب العام.'
}
public function test_what_a_started_cycle_uses_is_closed(): void
{
    // Cycle Q1 2027 with entry_started_at set: PATCH the 2000 version → 422 (F4's message);
    // POST a version from Q1 2027 → 422; from Q2 2027 → 201, then PATCH and DELETE it → 200.
    // With Q1 open only: PATCH the 2000 version → 200. DELETE it → 422 'لا تُحذف النسخة الأولى.'
}
// RuleVersionTest
public function test_the_decided_rules_are_the_first_version(): void
{
    // ruleVersionFor(any quarter)->rules() equals PerformanceRules::defaults(), with the values above.
}
public function test_thresholds_keep_their_order(): void
{
    // absences 3=>1 (not above 4=>1) → 422 'كل درجة أدنى تحتاج حداً أعلى من التي فوقها.'
    // tasks 4=>95 (not below 5=>95) → 422 'كل درجة أدنى تحتاج نسبة أقل من التي فوقها.'
    // min_day_share 0 or 101 → 422; entry_days 0 or 61 → 422.
}
public function test_rules_follow_the_same_closing_rule(): void  // as the template test, on /rules
```

- [ ] **Step 2: Run them to see them fail.** Run: `php artisan test --filter="TemplateTest|RuleVersionTest"`. Expected: FAIL, no table `performance_templates`. (`DocumentTemplateTest` may match the filter; only the two new files matter.)
- [ ] **Step 3: Implement.** The seeding migration inserts only when the table is empty; `down()` leaves the rows. A version in force is the latest `effective_from` on or before the quarter's first day. Creating a template and its first version is one transaction; creating is allowed whatever has started, since started evaluations keep their version's id.
- [ ] **Step 4: Run.** Same command plus `PermissionSeederTest`. Expected: PASS.
- [ ] **Step 5: Checkpoint.** Pint clean; nothing staged.

---

### Task 4: Who is evaluated, where, and by whom

**Files:**
- Create: `app/Modules/Performance/Support/CyclePerson.php`, `app/Modules/Performance/Services/CyclePeople.php`
- Test: `tests/Feature/Performance/CyclePeopleTest.php`

**Interfaces:**
- Consumes: `PerformanceCycle`, `Quarter`; `ManagementChain::attachTo(Collection): array<int, ?Employee>`, which reads each employee's `department_id`; `Department::subtreeIds(array): array`; `UnitManagers::generalManager()`.
- Produces:

```php
final readonly class CyclePerson
{
    public Employee $employee;
    public string $from;            // later of the quarter's start and hire_date
    public string $to;              // earlier of the quarter's end and termination_date
    public ?int $departmentId;      // F6
    public ?int $divisionId;        // the unit itself or its ancestor at DepartmentLevel::Division; the root's id for the root's own staff
    public ?int $jobTitleId;        // of the posting on $to, else the employee's own
    public ?int $evaluatorId;
    public bool $boardOnly;         // placed in the board's unit because they manage none
}
// CyclePeople
public function for(PerformanceCycle $cycle): Collection;       // of CyclePerson, keyed by employee id, ordered by id
public function undated(): Collection;                          // Employee: منتهي الخدمة, not deleted, no termination_date (F7)
```

- [ ] **Step 1: Write the failing tests.** `people()` is `app(CyclePeople::class)->for($cycle)`.

```php
public function test_everyone_but_the_general_manager_is_in(): void
{
    // Whole company: every fixture person except gm. gm filed under BOD instead of GA → still out.
}
public function test_evaluators_follow_the_tree(): void
{
    // staff → headA1; headA1 → headA; headA → gm; clerk1 → headPerf; headPerf → hrHead; hrHead → gm.
    // A1's post vacant → staff → headA.
}
public function test_a_division_manager_filed_under_the_board_counts_with_their_division(): void
{
    // headB (filed in BOD): departmentId B, divisionId B, evaluatorId gm, boardOnly false.
    // headA (filed in A): departmentId A, divisionId A, evaluatorId gm.
}
public function test_the_board_is_no_step_in_the_chain(): void
{
    // A person filed in BOD who manages nothing: boardOnly true, evaluatorId gm,
    // and still gm after BOD.manager_id is set to headA2, a new employee.
}
public function test_a_transfer_after_the_quarter_changes_nothing(): void
{
    // On 2027-04-02 staff moves to B. → departmentId A1, evaluator headA1.
    // staff2 moved to B on 2027-03-30 → departmentId B, evaluator headB.
    // headA1 given the post of B on 2027-04-02 with a transfer to B → departmentId A1.
}
public function test_who_worked_any_part_of_the_quarter_is_in(): void
{
    // hired 2027-03-31 → in, from 2027-03-31. Hired 2027-04-01 → out.
    // terminated 2027-01-01 → in, to 2027-01-01. Terminated 2026-12-31 → out.
    // terminated 2027-02-10 and then deleted → in. Deleted with no termination_date → out.
    // منتهي الخدمة with no date → out, and in undated(). hire_date null → in, from 2027-01-01.
}
public function test_chosen_units_bring_their_subtree(): void
{
    // units [A] → headA, headA1, staff, staff2. units [B] → headB.
    // An employee with no unit is in the whole company's cycle only, with null unit, division and evaluator.
}
public function test_a_dissolved_unit_still_finds_a_manager(): void
{
    // Office under A1, its one employee posted there, then the office soft-deleted → evaluator headA1, divisionId A.
}
public function test_the_cost_does_not_grow_with_the_company(): void
{
    // Query count for the fixture equals the count with 40 more staff in A1.
}
```

- [ ] **Step 2: Run them to see them fail.** Run: `php artisan test --filter=CyclePeopleTest`. Expected: FAIL, class `CyclePeople` not found.
- [ ] **Step 3: Implement.** Load all departments once, trashed included, keyed by id; placement, division and the board's test read that map. For the chain, hand `attachTo` a **clone** of each employee whose `department_id` is their placement, or the root's id when the placement is the board's unit, so the board is never climbed through; the real employee is never changed or saved. The managed unit is the live department whose `manager_id` is the employee.
- [ ] **Step 4: Run.** Same command. Expected: PASS.
- [ ] **Step 5: Checkpoint.** Pint clean; nothing staged.

---

### Task 5: The share of days, and readiness

**Files:**
- Create: `app/Modules/Performance/Support/QuarterFigures.php`, `app/Modules/Performance/Services/QuarterDays.php`, `app/Modules/Performance/Services/CycleReadiness.php`
- Modify: `CycleController.php`, module `routes.php`
- Test: `tests/Feature/Performance/QuarterDaysTest.php`, `tests/Feature/Performance/CycleReadinessTest.php`

**Interfaces:**
- Consumes: `CyclePerson`, `CyclePeople` (Task 4); `AttendanceDays::for(Collection $employees, string $from, string $to): array<int, array<string, DayFacts>>`; `DayFacts::working()`, `->state`, `->in`.
- Produces:

```php
final readonly class QuarterFigures
{
    public int $scheduled;          // days with a shift, from $person->from to $person->to
    public int $leave;              // of them, state OnLeave or Excused
    public int $employedDays;       // calendar days, inclusive
    public int $quarterDays;
    public int $missingCheckouts;   // distinct check-ins ($day->in->id) whose day is MissingCheckout
    public function share(): float;             // percent, two decimals; 0.0 with nothing scheduled
    public function meets(int $minimum): bool;  // F8; false with nothing scheduled
}
// QuarterDays
public function for(Collection $people, Quarter $quarter): array;   // employee id → QuarterFigures
```

  - `GET /cycles/{cycle}/readiness`: `{over: bool, people: int, settle: {missing_checkouts: [{employee, count}], unclassified_warnings: [{employee, count}], without_manager: [employee], under_the_board: [employee], undated_departures: [employee]}, vacant: {general_manager: bool, hr_manager: bool}}`. An employee is `EmployeeStub::from()`. `over` is `today > ends_on`.

- [ ] **Step 1: Write the failing tests.** Leave through `FakesApprovedLeave::grantLeave`. Q1 2027 has 90 days and 13 Fridays: the office is scheduled **77** days, a guard from 2027-01-01 **45**.

```php
// QuarterDaysTest
public function test_office_staff_against_sixty_percent(): void
{
    // No leave: scheduled 77, share 100.0.
    // 30 scheduled days of leave → 47/77 = 61.04, meets(60) true. 31 → 46/77 = 59.74, false.
}
public function test_a_guard_is_measured_on_their_own_days(): void
{
    // scheduled 45. Leave over 18 of them → 27/45 = 60.0, true. 19 → 57.78, false.
}
public function test_an_excuse_subtracts_and_an_absence_does_not(): void
{
    // Never checked in, no leave: share 100.0 (all absences). One excused day → leave 1.
}
public function test_days_before_the_hire_date_are_not_read(): void
{
    // Hired 2027-02-06: employedDays 54, scheduled counts from 02-06 only, share 60.0, meets(60) true.
    // Hired 2027-02-07: 53/90 → 58.89, false.
}
public function test_a_holiday_is_not_scheduled(): void
{
    // Official holiday 2027-01-02..03 → office scheduled 75, share 100.0.
}
public function test_a_missing_checkout_counts_once_a_duty(): void
{
    // Guard, one check-in on 2027-01-01 left without a check-out, closed as missing → missingCheckouts 1 (three days show it).
    // After HR corrects it (PATCH /api/attendance/records/{id}/checkout) → 0.
}
// CycleReadinessTest
public function test_readiness_lists_what_to_settle(): void
{
    // Each of the five lists holds exactly its person; a warning issued 2026-12-31 or classified is not listed.
    // Cycle on [A]: a missing check-out in B is not listed.
}
public function test_readiness_says_whether_the_quarter_is_over_and_who_is_missing(): void
{
    // Today 2027-03-31 → over false; 04-01 → true. Vacate the root's and HR's posts → both vacant true.
}
```

- [ ] **Step 2: Run them to see them fail.** Run: `php artisan test --filter="QuarterDaysTest|CycleReadinessTest"`. Expected: FAIL, class `QuarterDays` not found.
- [ ] **Step 3: Implement.** Read `AttendanceDays` for the whole quarter in chunks of 50 people, then clip each person's dates to their own `from`–`to`: attendance does not know the hire date. HR's unit is `config('leave.hr_unit_code')`, read through `HrSenders::hrUnit()`. `undated_departures` is the same list for every cycle.
- [ ] **Step 4: Run.** Same command. Expected: PASS.
- [ ] **Step 5: Checkpoint.** Pint clean; nothing staged.

---

### Task 6: Starting entry, and extending it

**Files:**
- Create: `database/migrations/Performance/2026_12_18_130000_create_performance_evaluations_table.php`, `…_130100_add_rule_version_to_performance_cycles_table.php`, `…_130200_create_performance_cycle_extensions_table.php`
- Create in `app/Modules/Performance`: `Enums/EvaluationStatus.php`, `Enums/NotIssuedReason.php`, `Models/{PerformanceEvaluation,PerformanceCycleExtension}.php`, `Services/{CycleStart,CycleDeadlines}.php`, `Requests/ExtendEntryRequest.php`
- Modify: `PerformanceCycle.php`, `CycleController.php`, `CycleResource.php`, `TemplateController.php` (F5), `routes.php`, `AppServiceProvider.php` (aliases `performance_evaluation`, `performance_cycle_extension`)
- Test: `tests/Feature/Performance/CycleStartTest.php`, `tests/Feature/Performance/CycleExtensionTest.php`

**Interfaces:**
- Consumes: `CyclePeople::for`, `QuarterDays::for`, `QuarterFigures`, `PerformanceVersions`, `PerformanceRules`.
- Produces:
  - `enum EvaluationStatus: int { Entry = 1; Review = 2; Verification = 3; Approval = 4; Published = 5; NotIssued = 6; }`, labels «إدخال الدرجات», «مراجعة المدير الأعلى», «تحقق الموارد البشرية», «اعتماد المدير العام», «منشور», «لم يصدر تقييم».
  - `enum NotIssuedReason: int { Suspended = 1; NoManager = 2; NotEnoughDays = 3; NotEnoughCriteria = 4; }`, labels «موقوف عن العمل», «لا مدير له في الهيكل», «أيام العمل أقل من الحد الأدنى», «المعايير المُقيَّمة أقل من الحد الأدنى» (4 is piece 3's).
  - `performance_evaluations`: `cycle_id`, `employee_id` (unique pair); `department_id`, `division_id`, `job_title_id`, `evaluator_id` (all nullable, `nullOnDelete`); `template_version_id` (restrict); `status`; `not_issued_reason` null; `employed_from`, `employed_to` (dates); `scheduled_days`, `leave_days` (unsigned smallint); `work_share` decimal(5,2); `status_since` timestamp; timestamps. Indexes `(cycle_id, division_id, status)`, `(evaluator_id, status)`. **No `HasAuditLog`**: this table will hold scores (§10); its history is the event log of piece 2.
  - `performance_cycles.rule_version_id`, null until entry starts, restrict.
  - `performance_cycle_extensions`: `cycle_id`, `division_id` null (all), `due_on`, `reason` string(500), `created_by`; `HasAuditLog`.
  - `CycleStart::start(PerformanceCycle $cycle, User $by): PerformanceCycle`.
  - `CycleDeadlines::dueOn(PerformanceCycle $cycle, ?int $divisionId): string` (F11); `extend(PerformanceCycle $cycle, ?int $divisionId, string $dueOn, string $reason, User $by): PerformanceCycleExtension`.
  - Routes under `permission:performance.cycles.manage`: `POST /cycles/{cycle}/start`, `POST /cycles/{cycle}/extensions {department_id?, due_on, reason}`.
  - `GET /cycles/{cycle}` gains `progress: {total, by_status, divisions: [{id, name, due_on, total, by_status}]}`, counts only, where `by_status` is keyed by status value with zeros present.

- [ ] **Step 1: Write the failing tests.**

```php
// CycleStartTest
public function test_starting_creates_one_evaluation_each(): void
{
    // POST start → 200 'بدأ إدخال التقييمات.' status 2, entry_due_on 2027-04-13 (today + 10), rule_version_id set.
    // staff: status 1, department A1, division A, evaluator headA1, scheduled_days 77, work_share 100.00,
    // employed 2027-01-01..2027-03-31, the default template's version. headB: division B, evaluator gm. No row for gm.
}
public function test_those_not_evaluated_are_closed_with_the_reason(): void
{
    // Suspended → status 6, reason 1. No unit → reason 2. Hired 2027-03-01 → reason 3.
    // Suspended and hired 2027-03-01 → reason 1 (F9).
}
public function test_a_leaver_with_enough_days_is_evaluated(): void
{
    // Terminated 2027-03-15 → 74/90 of the quarter = 82.22 → status 1.
}
public function test_it_is_refused_before_the_quarter_ends(): void
{
    // Today 2027-03-31 → 422 'لا يبدأ التقييم قبل انتهاء الربع.'; 2027-04-01 → 200.
}
public function test_starting_twice_creates_one_set(): void
{
    // Second POST → 422 'بدأ إدخال هذه الدورة من قبل.'; the row count is unchanged.
    // Through the service with a stale model (loaded before the first start) → the same refusal.
}
public function test_a_cycle_with_nobody_in_it_is_refused(): void
{
    // Units [an empty unit] → 422 'لا موظفين في هذه الدورة.', status still 1.
}
public function test_a_cycle_where_nobody_is_evaluated_completes_at_once(): void
{
    // Units [a section whose only employee is suspended] → status 3.
}
public function test_a_started_cycle_keeps_its_versions(): void
{
    // A template from Q2 2027 and new rules from Q2 2027 change no id stored in Q1's rows.
    // Moving staff, changing A1's manager, adding a leave or a holiday changes no stored value either.
}
public function test_each_job_title_gets_its_template(): void
{
    // An engineer's evaluation carries the office template's version; deleting that template → 422 'استُعمل هذا القالب في تقييمات، فلا يُحذف.'
}
public function test_progress_counts_by_division(): void
{
    // GET the cycle: total, by_status {1: n, 6: m, others 0}, and each division's share; no employee name in the JSON.
}
// CycleExtensionTest
public function test_hr_extends_for_one_division_or_all(): void
{
    // Extend A to 2027-04-20: dueOn(A) 04-20, dueOn(B) 04-13. Extend all to 04-16: A 04-20, B 04-16.
}
public function test_an_extension_only_lengthens(): void
{
    // due_on not after the division's current deadline → 422 'التاريخ الجديد يجب أن يكون بعد المهلة الحالية.'
    // For all: refused only when not after the cycle's own latest "all" deadline.
    // due_on before today, no reason → 422. Cycle not in entry → 422 'هذه الدورة ليست في مرحلة الإدخال.'
    // A division with no evaluation in the cycle → 422.
}
```

- [ ] **Step 2: Run them to see them fail.** Run: `php artisan test --filter="CycleStartTest|CycleExtensionTest"`. Expected: FAIL, 404 on `/start`.
- [ ] **Step 3: Implement `CycleStart::start`.** In one transaction: lock the cycle's row and re-read it; refuse by status, then by date; find people and figures; insert the rows in chunks; set the cycle. If no evaluation is left in status Entry, the cycle completes at once. The minimum is the rule version's `minDayShare`, and the first deadline is today plus `entryDays`.
- [ ] **Step 4: Run.** Same command plus `TemplateTest`. Expected: PASS.
- [ ] **Step 5: Run the migrations on MySQL's grammar.** Run: `php artisan migrate --pretend --database=mysql --path=database/migrations/Performance --path=database/migrations/HR` **only if** it can be pointed at a throwaway MySQL database. Otherwise do not run it, and report that MySQL is unchecked.
- [ ] **Step 6: Checkpoint.** Pint clean; nothing staged.

---

### Task 7: Documents, and the whole suite

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (new `## 23. Performance — تقييم الأداء`; the warnings part of HR's section), `docs/superpowers/specs/2026-12-16-performance-evaluation-design.md`, `docs/START_HERE.md`
- Create: `docs/manual-test-scenarios/performance-foundation.md`, in Arabic (if the backend keeps them elsewhere, beside its others)

- [ ] **Step 1: Write the API section**: every route above with its permission, body, one real response, and each refusal's message.
- [ ] **Step 2: Write F1–F12 into the spec** as `## 17. Settled in the plans`, with the date; correct §7.1 for F6 and F7, §6 and §12 for F3, and add to piece 5's row in §15 that the warning's type becomes compulsory there.
- [ ] **Step 3: Update `START_HERE.md`**: piece 1 built, its branch, what is next; and the deploy's three permissions.
- [ ] **Step 4: Walk it once on a throwaway SQLite file** with `dev:clock` set to 2027-04-03, through HTTP: create two warning types, open Q1 2027, read readiness, start, extend, read progress. Write the steps as the manual scenarios. Delete the file afterwards.
- [ ] **Step 5: Run everything.** Run: `php artisan test`, output to a file in the workspace, read its tail. Expected: all pass. Then `vendor/bin/pint --test`. Expected: clean.
- [ ] **Step 6: Checkpoint.** `git status` shows only this plan's files and the untracked study PDF, which is never staged.
