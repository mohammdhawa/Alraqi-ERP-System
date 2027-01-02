# HR's home and the Excel files, backend — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One request answers everything on HR's home, every number of it opens a list that agrees with it, and five lists become Excel files that show nobody more than their screen does.

**Architecture:** `GET /api/hr/home` asks the services that already serve each page and holds no rule of its own. Each export is the list's route with `/export`, the same form request and the same query unpaged, described as an `ExportFile` that one shared writer turns into `.xlsx`. Four lists gain the filters the numbers need.

**Tech Stack:** Laravel 12, PHP 8.2, OpenSpout 4.28 (already required), PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2027-01-02-hr-home-and-exports-design.md` (approved 2027-01-02), part 1 of §7. Not the dashboard (part 2). Work on the local branch `hr-home-reports`, cut from `main` at `0741529`.

**Commits:** the owner decides them. No task commits; each ends with its tests green and Pint clean.

## Global Constraints

- "Each line needs the permission of the page it opens, and is left out without it." "A line without permission is absent from the answer, never 0." (§4.2, §7)
- The home opens for `hr.employees.view`, `hr.papers.manage`, `hr.contracts.manage`, `hr.separations.manage` or `hr.requests.view`; not for attendance alone. (§4.2)
- "Nothing is stored or cached." (§4.3)
- "Additions only; every list answers as it does now without them." (§5)
- "It exports what the page shows now: its tab, its filters and its order, all pages of it." (§6.1) Whoever may read a list may export it.
- "Dates are real dates and numbers are real numbers." "Staff, phone and ID numbers are text." "No cell is ever a formula." (§6.2)
- Salary columns need `hr.employees.viewSalary` and the ID number `hr.employees.viewIdentity`; without it "the column is not there". Rows out of its reach say «غير متاح لك». Salary columns are in the employees file alone. (§6.3)
- "The leave file leaves out the reason the employee wrote." (§6.4)
- "The row is written before the file is sent. If it cannot be written, there is no file." (§6.5)
- No migration and no new permission. (§7)
- `API_BUILD_STANDARD.md`: thin controllers with `ApiRespond`, services, form requests, Arabic messages, `auth:sanctum` and `audit` middleware, fixed query counts, Pint clean on the files touched.
- Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` or `schema:dump`; the owner's `raqi_erp` is not touched. Never open or repeat the values of the Postman collection's variables.

## Decisions this plan makes (E1–E8)

Those marked ★ add to the design or settle something it left open; the owner should know them.

- **E1 ★ — The whole workbook prints sideways.** The Excel library sets the page once for a file, not for each sheet, so the summary prints on sideways A4 too, as wide as one page.
- **E2 ★ — In the leavers' file, تاريخ التعيين is the start of the period that ended.** Someone who came back carries their return date on their record; the separation keeps the day that period began.
- **E3 — A division is the unit just under الإدارة العامة**, whatever its level, so nobody falls out of the table. People directly in الإدارة العامة have a row; in the files its name stands in the الإدارة column.
- **E4 — A dissolved division that still has people keeps its row, without a link**: the lists refuse a unit that is gone.
- **E5 — The file is made and its copy deleted before the first byte is sent.** It is small, and nothing can then be left on the disk by a broken download.
- **E6 — «عند مدير الموارد البشرية» means the step's approver is whoever manages the unit coded as HR today** (`config('leave.hr_unit_code')`), and the approval is undecided. A step reassigned to someone else is not with HR; a step that reached them by another road is.
- **E7 — Joined and left count people, whatever happened since.** Someone who joined on the 3rd and left on the 10th is in both, as in the two lists.
- **E8 — Times become dates in the company's timezone** before they are written, so that a request sent after midnight keeps its day.

## Review Focus

- **Someone who came back this year and left again,** or is pending. Expected: each row with its own period's dates. Task 8 `test_each_period_has_its_own_dates`.
- **A reader whose salary permission covers one section, exporting the company.** Expected: no other row's salary anywhere in the file, the summary included. Task 7 `test_salary_out_of_reach_is_not_in_the_file`.
- **Text that Excel would run or spoil:** `=1+1`, `+963…`, a leading zero, a 16-digit account. Expected: read back exactly as stored. Task 6 `test_text_stays_text`.
- **A list over many pages.** The page shows 15; the file has all, in the page's order. Tasks 7–9 `test_…_holds_the_whole_list_in_its_order`.
- **The home read before work, on a Friday, on the first of the month, and by someone with no employee record.** Expected: an answer, never an error. Task 5 `test_odd_moments`.

## File structure

| File | Responsibility |
|---|---|
| `app/Modules/Departments/Support/UnitPath.php` | a unit's إدارة، قسم and مكتب, for every unit in one read |
| `app/Modules/HR/Support/Headcount.php` | the table: divisions by employment type |
| `app/Modules/HR/Services/HrHome.php`, `Controllers/HrHomeController.php` | the home |
| `app/Modules/Approvals/Support/WithHrManager.php` | E6, one rule |
| `app/Modules/Approvals/Services/ApprovalList.php` | the query of the general list, out of its controller, so that the home counts it |
| `app/Shared/Export/ExportColumn.php`, `ExportFile.php` | what a file is |
| `app/Shared/Export/ExportWriter.php` | `ExportFile` → bytes; the only code that knows OpenSpout |
| `app/Shared/Export/ExportDownload.php` | the audit row, then the response |
| `app/Modules/HR/Support/PeopleFilterWords.php` | unit, person and search filters in words |
| `app/Modules/HR/Exports/EmployeesExport.php`, `ContractsExport.php`, `SeparationsExport.php`; `app/Modules/Attendance/Exports/MonthlyExport.php`; `app/Modules/Leave/Exports/LeaveExport.php` | each file's columns, totals and filters |

Tests: `tests/Feature/HR/Home/`, `tests/Feature/Exports/` with a trait `ReadsExports`, and the tests of each list touched.

---

### Task 1: The employees list's filters

**Files:** Modify `app/Modules/HR/Services/EmployeeService.php`, `Requests/EmployeeIndexRequest.php`. Test: `tests/Feature/HR/EmployeeListFiltersTest.php`.

**Interfaces — Produces:**
- Query keys: `employed` boolean (`1`: نشط and موقوف; `0` is the same as leaving it out), `employment_type` (`EmploymentType`), `hired_from`, `hired_to` (`Y-m-d`, `hired_to` not before `hired_from`), `with_sub_units` boolean. None is salary-gated.
- `EmployeeService::whole(RowScope $scope, array $filters = [], ?string $sort = null): Collection`, the same query unpaged, managers attached. It replaces `all()`, if nothing calls that.

- [ ] **Step 1: Write the failing tests.** `test_employed_leaves_out_who_left`; `test_by_employment_type`; `test_by_hire_date`, both ends included; `test_a_unit_with_what_is_under_it`: without `with_sub_units` the division's own people only, with it its section's and office's too, and a reader scoped to the section still sees the section alone; `test_bad_values_are_refused`: 422 on `employment_type=9`, on `hired_to` before `hired_from` and on `hired_from=1/1`.
- [ ] **Step 2: Run** `php vendor/bin/phpunit tests/Feature/HR/EmployeeListFiltersTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** `Department::subtreeIds()` for the units, `scopeEmployed()` for the first.
- [ ] **Step 4: Run** it with `EmployeeTest.php`, `EmployeeScopeTest.php` and `EmployeeSalaryFilterTest.php`. Expected: PASS.

---

### Task 2: Who has not checked in yet

**Files:** Modify `app/Modules/Attendance/Services/AttendanceReportService.php`, `Requests/AbsentTodayRequest.php`, `Controllers/AttendanceReportController.php`. Test: `tests/Feature/Attendance/AttendanceAbsentTodayTest.php`.

**Interfaces — Produces:**
- `GET /api/attendance/absent-today?state=not_yet`. Anything but `absent` or `not_yet` is 422. `absent` is the default.
- `AttendanceReportService::absent(User $user, string $date, array $filters, ?string $sort, int $perPage, bool $notYet = false)`. Not yet: `$shift->startsAt <= now < $shift->endsAt`, no accepted check-in, and the same rule on leave as absence.
- `AttendanceReportService::lastWorkingDayBefore(string $date): ?string`, by the default schedule, looking back 31 days.

- [ ] **Step 1: Write the failing tests.** `test_not_yet_until_the_shift_ends`: at 07:59 nobody is in either list; at 08:00 and 15:59 the person is «not yet» alone; at 16:00 absent alone. `test_not_yet_leaves_out_who_is_explained`: checked in, on leave, excused, suspended, no account. `test_the_last_day_worked`: on a Saturday, Thursday; after a holiday on that Thursday, Wednesday.
- [ ] **Step 2: Run** the file. Expected: the new ones FAIL.
- [ ] **Step 3: Implement,** one condition beside the other in the loop that exists.
- [ ] **Step 4: Run** `tests/Feature/Attendance`. Expected: PASS.

---

### Task 3: With HR's manager

**Files:** Create `WithHrManager.php`, `ApprovalList.php`. Modify `Approvals/Models/ApprovalStep.php`, `Services/ApprovalInbox.php`, `Controllers/ApprovalListController.php`, `Requests/ApprovalsIndexRequest.php`, `Requests/Services/RequestPage.php`, `Requests/Requests/RequestsIndexRequest.php`. Test: `tests/Feature/Approvals/WithHrManagerTest.php`, `tests/Feature/Requests/RequestPageTest.php`.

**Interfaces — Produces:**
- `ApprovalStep::scopeCurrent(Builder $query)`: pending, and the lowest pending order of its approval. Taken out of `ApprovalInbox::pendingFor()`, which now uses it.
- `WithHrManager::id(): ?int`, the manager today; `WithHrManager::apply(Builder $approvals): void`, pending approvals with a current step whose approver they are. No manager: no rows.
- `ApprovalList::query(User $user, array $filters = [], array $statuses = [], bool $withHr = false): Builder`, scope and hidden types included.
- `with_hr` boolean on `GET /api/approvals` and `GET /api/requests`, in the page's `counts` too. Not on the personal inbox.

- [ ] **Step 1: Write the failing tests.** `test_only_what_is_with_hr_now`: a leave still with the direct manager is out; once they approve it is in; once HR decides it is out. `test_it_follows_the_post`: the unit gets another manager, and what waits for the old one is out. `test_a_vacant_post_has_nothing`. `test_reassigned_away_is_not_with_hr`. On the requests page: the same with a request, and the counts follow the filter.
- [ ] **Step 2: Run** both files. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/Approvals tests/Feature/Requests tests/Feature/Leave`. Expected: PASS.

---

### Task 4: Units and the headcount table

**Files:** Create `UnitPath.php`, `Headcount.php`. Test: `tests/Feature/Departments/UnitPathTest.php`, `tests/Feature/HR/Home/HeadcountTest.php`.

**Interfaces — Produces:**
- `UnitPath::load(): self`, one query, dissolved units included. `of(?int $unitId): array{division: ?string, section: ?string, office: ?string}`. `divisionOf(?int $unitId): ?Department` (E3): the unit under الإدارة العامة on the way up, or الإدارة العامة itself.
- `Headcount::of(Collection $employees, UnitPath $units): array`:

```php
[
    'types' => [['value' => 1, 'label' => 'متعاقد'], /* … */ ['value' => null, 'label' => 'غير محدد']],
    'rows'  => [[
        'unit'           => ['id' => 2, 'name' => 'إدارة أ'],  // null: «بلا وحدة»
        'with_sub_units' => true,                              // false for الإدارة العامة
        'linked'         => true,                              // false when dissolved, or no unit
        'counts'         => [12, 3, 0, 40, 1],                 // in the order of types
        'total'          => 56,
    ]],
    'totals' => ['counts' => [/* … */], 'total' => 185],
]
```

Rows: divisions by name, then الإدارة العامة, then بلا وحدة; a row with nobody is left out. «غير محدد» is in `types` only when someone has none.

- [ ] **Step 1: Write the failing tests.** An office under a section, and one directly under a division (section null); people in a dissolved section; a dissolved division (`linked` false); someone in الإدارة العامة; no unit; no type. The totals equal the number of people.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.

---

### Task 5: HR's home

**Files:** Create `HrHome.php`, `HrHomeController.php`. Modify `app/Modules/HR/routes.php`. Test: `tests/Feature/HR/Home/HrHomeTest.php`.

**Interfaces — Consumes:** Tasks 1–4. **Produces:** `GET /api/hr/home`, 403 «ليس لديك الصلاحيات الكافية لتنفيذ هذا الإجراء.» without any of the five. Keys without permission are absent, and a card with no keys is absent:

```json
{
  "as_of": "2027-01-02T10:05:00+03:00", "date": "2027-01-02", "month_from": "2027-01-01",
  "employees":  { "whole_company": true, "total": 185, "suspended": 2, "joined": 3,
                  "table": {}, "left": 1, "left_unrecorded": 0 },
  "attendance": { "whole_company": true, "present": 148, "not_yet": 12, "on_leave": 9, "absent": 0,
                  "last_working_day": { "date": "2026-12-31", "absent": 4 } },
  "contracts":  { "whole_company": true, "ending": 6, "ended": 1, "missing": 14 },
  "papers":     { "whole_company": true, "required_set": false, "missing": null, "expired": 2, "expiring": 4 },
  "waiting":    { "whole_company": true, "papers": 5, "hr_manager": true, "requests": 2, "leave": 3 }
}
```

- `whole_company` is false when the permission behind any line shown does not cover everything.
- `papers.missing` is null while no required paper is recorded. `hr_manager` is false while the post is vacant; `requests` and `leave` are then null. `last_working_day` is null when there is none in reach of 31 days.
- Sources: `EmployeeService::whole()` (with Task 1's filters) and `Headcount`; `SeparationPage::counts()` with `from` and `to`; `AttendanceReportService::daily()['summary']['present']`, `absent()` totals; `OnLeaveRoster::page()` total; `ContractStatusList::counts()`; one `PaperStatusList::rows()`; `PaperUploads::waitingFor()`; `RequestPage::counts()` and `ApprovalList` with `subject_type=leave_request`, both with HR's manager.

- [ ] **Step 1: Write the failing tests**

```php
/** Every number, and the address it opens. */
public function test_every_number_agrees_with_the_list_it_opens(): void
{
    $home = $this->getJson('/api/hr/home')->assertOk()->json('data');
    $month = "from={$home['month_from']}&to={$home['date']}";

    foreach ([
        'employees.total'           => '/api/hr/employees?employed=1',
        'employees.suspended'       => '/api/hr/employees?status=2',
        'employees.joined'          => "/api/hr/employees?hired_from={$home['month_from']}&hired_to={$home['date']}",
        'employees.left'            => "/api/hr/separations?state=closed&{$month}",
        'employees.left_unrecorded' => "/api/hr/separations?state=unrecorded&{$month}",
        'attendance.not_yet'        => '/api/attendance/absent-today?state=not_yet',
        'attendance.absent'         => '/api/attendance/absent-today',
        'attendance.on_leave'       => '/api/leave/on-leave',
        'attendance.last_working_day.absent' => "/api/attendance/absent-today?date={$home['attendance']['last_working_day']['date']}",
        'contracts.ending'          => '/api/hr/contracts?state=ending',
        'contracts.ended'           => '/api/hr/contracts?state=ended',
        'contracts.missing'         => '/api/hr/contracts?state=missing',
        'papers.missing'            => '/api/hr/paper-status?state=missing',
        'papers.expired'            => '/api/hr/paper-status?state=expired',
        'papers.expiring'           => '/api/hr/paper-status?state=expiring',
        'waiting.papers'            => '/api/hr/paper-uploads',
        'waiting.requests'          => '/api/requests?with_hr=1',
        'waiting.leave'             => '/api/approvals?subject_type=leave_request&with_hr=1',
    ] as $number => $address) {
        $this->assertSame($this->getJson($address)->assertOk()->json('meta.total'), data_get($home, $number), $number);
    }
}
```

  It runs twice, for a company-wide reader and for one scoped to a division, over a company in which every number is at least 1 for both (asserted first). The same for each linked row of the table: `?employed=1&department_id=…`, with `with_sub_units=1` where the row says so; and `attendance.present` against the daily board's summary.

  Also `test_a_line_without_its_permission_is_absent`, each permission alone, the exact keys; `test_attendance_alone_does_not_open_it` (403); `test_nothing_required_yet` and `test_a_vacant_hr_post`, the nulls above; `test_odd_moments`: 06:00, a Friday, the 1st, and an account with no employee: 200 each; `test_the_queries_do_not_grow`: the same number for 5 people and for 40.
- [ ] **Step 2: Run** `tests/Feature/HR/Home`. Expected: FAIL (404).
- [ ] **Step 3: Implement.** The route carries `auth:sanctum` and `audit`; the controller checks the five.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Measure.** A throwaway test, deleted after, with 250 and then 1,000 employees with a shift, a contract and a paper: the time of one request. Expected at 250: under a second. If not, find the slow part before going on; record both figures in the design's §4.3.

---

### Task 6: The writer, and the record of each file

**Files:** Create the four files of `app/Shared/Export/`, `PeopleFilterWords.php`. Modify `app/Shared/Support/AuditEventCatalogue.php`. Test: `tests/Feature/Exports/ExportWriterTest.php`, `ExportDownloadTest.php`, the trait `ReadsExports.php`.

**Interfaces — Produces:**
- `ExportColumn::text|date|number|yesNo(string $heading, Closure $value, float $width = 16): self`; `->onlyWhere(Closure $allowed): self`: for a row it refuses, the cell is the text «غير متاح لك» and `$value` is not called. `yesNo` writes «نعم» / «لا». Null is an empty cell.
- `new ExportFile(string $key, string $title, string $sheet, string $fileName, ?string $period, bool $wholeCompany, array $filters, array $totals, array $tables, array $columns, iterable $rows)`. `filters` and `totals` are lists of `[label, value]`; a table is `['title' => string, 'head' => list<string>, 'rows' => list<list<string|int>>]`.
- `ExportWriter::bytes(ExportFile $file, string $by, CarbonInterface $at): string`.
- `ExportDownload::send(ExportFile $file, Request $request, bool $salary = false, bool $identity = false): Response`: bytes, then the audit row, then the response. `Cache-Control: private, no-store`; the Arabic name in `filename*`, `report.xlsx` in `filename`.
- Audit event `hr_report_exported`, «تصدير تقرير إلى Excel», in `GROUP_HR`; metadata `{report, filters, rows, salary, identity}`, `filters` being the request's validated values.
- `PeopleFilterWords::of(array $filters): array`: «الوحدة: {names} وما تحتها», «الموظف: {names}», «البحث: {text}».
- `ReadsExports::export(string $url): array{summary: list<list<mixed>>, head: list<string>, rows: list<array<string, mixed>>, text: string, name: string}`: requests it, asserts 200, reads it back with OpenSpout, rows keyed by heading; `text` is every cell's text joined.

**The summary sheet, «الملخص»**, in order: «شركة الراقي»; the title; the period, or «كما في {Y-m-d H:i}»; «التصفية» with one line for each filter, or «بلا تصفية»; «صدّره {name}، {Y-m-d H:i}»; when not the whole company, «ضمن الوحدات المسموحة لمُصدِّر الملف.»; the totals; the tables. **Both sheets:** right to left, sideways A4, one page wide. **The second:** a bold heading row, frozen and repeated in print, filter arrows on every column, dates as `yyyy-mm-dd`.

- [ ] **Step 1: Write the failing tests.** `test_text_stays_text`: `=1+1`, `+963944000111`, `-5`, `@a`, `0944000111` and `1234567890123456` come back as those strings, and the sheet's XML holds no `<f>`. `test_dates_and_numbers_are_real`. `test_an_empty_list_is_a_file_with_headings`. `test_the_summary_says_what_it_is`, the lines above, filtered and not, whole and not. `test_it_is_set_up_to_be_read_and_printed`: from the file's XML, right to left, the frozen row, the filter range, landscape, one page wide, the repeated row. `test_each_file_is_on_record`: one row, its metadata, its user. `test_no_record_no_file`: the audit service made to throw gives a 500 that is not a workbook; no temporary file stays, here or after a success.
- [ ] **Step 2: Run** `tests/Feature/Exports`. Expected: FAIL.
- [ ] **Step 3: Implement.** Cells are made with `new StringCell`, `NumericCell` and `DateTimeCell`, never `Cell::fromValue()`: it turns text beginning with `=` into a formula. Written to a temporary file, read, and deleted in `finally`.
- [ ] **Step 4: Run** it with `tests/Feature/Shared/AuditEventCatalogueTest.php`. Expected: PASS.

---

### Task 7: The employees file

**Files:** Create `EmployeesExport.php`. Modify `EmployeeController.php`, `HR/routes.php` (above `employees/{employee}`). Test: `tests/Feature/Exports/EmployeesExportTest.php`.

**Interfaces — Produces:** `GET /api/hr/employees/export`, `permission:hr.employees.view`, `EmployeeIndexRequest`, scope from `EmployeePolicy::listScope()`. `EmployeesExport::file(User $reader, array $filters, ?string $sort): ExportFile`, key `employees`, «الموظفون», `الموظفون-{today}.xlsx`.

Columns, in order: الرقم الوظيفي، الاسم، اللقب، اسم الأم، الجنس، تاريخ الميلاد، مكان الميلاد، الجنسية، الجنسية الثانية، محافظة الأصل، محافظة الإقامة، الحالة الاجتماعية، عدد الزوجات، عدد الأبناء، عدد البنات، الهاتف، الهاتف الثاني، البريد الإلكتروني، العنوان، الخدمة العسكرية، تاريخ التسريح، المرحلة الدراسية، المؤهل، الاختصاص، تاريخ التخرج، الإدارة، القسم، المكتب، المسمى الوظيفي، المدير المباشر، نوع التوظيف، مكان العمل، تاريخ التعيين، تاريخ انتهاء الخدمة، الحالة. With viewIdentity: رقم الهوية. With viewSalary: نوع النشاط، الدرجة التنظيمية، مستوى الخبرة، الرتبة الهندسية، سنوات الخبرة الصناعية، تعويض خطورة، تعويض ندرة، تعويض ازدواج وظيفي، درجة التميّز، نظام الراتب، الراتب المتفق عليه (number)، حساب الشام كاش (text)، مكان الراتب.

Totals: عدد الموظفين, then one for each status present. Table: «الموظفون حسب الإدارة ونوع التوظيف», from `Headcount` over the rows of the file.

- [ ] **Step 1: Write the failing tests.** `test_it_holds_the_whole_list_in_its_order`: 20 people, `sort=-hire_date`, a filter: the staff numbers equal the list's with `per_page=50`. `test_without_the_permissions_the_columns_are_not_there`: the headings exactly the 35, and neither the ID number nor the salary in `text`. `test_salary_out_of_reach_is_not_in_the_file`: viewSalary and viewIdentity over one section: its rows filled, the others «غير متاح لك», their values nowhere in `text`. `test_filtering_by_a_salary_field_without_it_is_refused` (422, no audit row). `test_my_own_end_of_service_is_empty`. `test_the_filters_in_words`, each filter of the list. `test_a_scoped_reader` gets their unit alone, and the line that says so; `test_no_permission` (403); the queries do not grow.
- [ ] **Step 2: Run.** Expected: FAIL. **Step 3: Implement,** the gates read from `RequestRowScopes::forUser()->covers()`, presence from `hasPermission()`.
- [ ] **Step 4: Run** `tests/Feature/Exports tests/Feature/HR/EmployeeTest.php`. Expected: PASS.

---

### Task 8: The contracts and end-of-service files

**Files:** Create `ContractsExport.php`, `SeparationsExport.php`. Modify `ContractController.php`, `SeparationController.php`, `SeparationPage.php`, `HR/routes.php`. Test: `tests/Feature/Exports/ContractsExportTest.php`, `SeparationsExportTest.php`.

**Interfaces — Produces:**
- `GET /api/hr/contracts/export` (`hr.contracts.manage`), key `contracts`, «العقود», `العقود-{today}.xlsx`, and with a tab «العقود، {state label}», `العقود-{state label with dashes}-{today}.xlsx`. Columns: الرقم الوظيفي، الاسم، الإدارة، القسم، المكتب، المسمى الوظيفي، نوع التوظيف، حالة العقد، نوع العقد، من، إلى، ينتهي فعلياً، الأيام الباقية، نسخة موقعة، رأي المدير، ملاحظة المدير، ملاحظة الموارد البشرية. The last three come from `ContractResource::for()`, so one's own are empty. Totals: how many in each state.
- `SeparationPage::whole(User $reader, string $state, array $filters): Collection`, of `EmployeeSeparation`, or of `Employee` for `unrecorded`; `rows()` uses the same query.
- `GET /api/hr/separations/export` (`hr.separations.manage`), declared above `separations/{separation}`, key `separations`, default tab `pending` as the page. Title: `closed` «المغادرون»; `unrecorded` «المغادرون بلا سبب مسجل»; the rest «إنهاء الخدمة، {status label}»; the file's name is the title with dashes, and today. Columns: الرقم الوظيفي، الاسم، الإدارة، القسم، المكتب، المسمى الوظيفي، تاريخ التعيين (E2)، آخر يوم عمل، السبب، الشركة، الحالة، تاريخ العودة. Totals: العدد, then each reason. Table: each إدارة and its count.

- [ ] **Step 1: Write the failing tests.** For both: the whole list in its order, each tab, a filter in words, scoped, 403. Contracts: `test_my_own_note_and_opinion_are_empty`, the values nowhere in `text`. Separations: `test_each_period_has_its_own_dates`: someone who left, came back and left again has two rows, each with its own تاريخ التعيين, the first with تاريخ العودة; `test_my_own_is_not_there`; `test_the_title_says_the_tab`.
- [ ] **Step 2: Run.** Expected: FAIL. **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/Exports tests/Feature/HR/Contracts tests/Feature/HR/Separations`. Expected: PASS.

---

### Task 9: The attendance and leave files

**Files:** Create `MonthlyExport.php`, `LeaveExport.php`. Modify `AttendanceReportController.php`, `Attendance/routes.php`, `LeaveRequestController.php`, `LeaveRegister.php`, `Leave/routes.php`. Test: `tests/Feature/Exports/MonthlyExportTest.php`, `LeaveExportTest.php`.

**Interfaces — Produces:**
- `GET /api/attendance/report/monthly/export` (`attendance.records.view`), from `AttendanceReportService::monthly()`, key `attendance_monthly`, «الدوام الشهري», `الدوام-الشهري-{from}-{to}.xlsx`. Columns: الرقم الوظيفي، الاسم، الإدارة، القسم، المكتب, then, by the page's own headings: الأيام المحسوبة، الحضور، إجازة، غياب بعذر، عذر بخصم، عذر بلا خصم، غياب، مرفوض، انصراف مفقود، مرات التأخر، دقائق التأخر، مرات الانصراف المبكر، دقائق الانصراف المبكر، مرات العمل الإضافي، دقائق العمل الإضافي، مرات نقص الساعات، دقائق نقص الساعات، خارج الدوام، ساعات العمل، نسبة الحضور (%). All numbers. Totals: every key of the report's `totals`, أيام العمل, and «محسوب حتى {counted_to}».
- `LeaveRegister::whole(User $user, array $filters): array{rows: Collection, summary: array}`; `page()` shares its query and its days.
- `GET /api/leave/requests/export` (`leave.requests.view`), key `leave`, «الإجازات», `الإجازات-{from}-{to}.xlsx`. Columns: الرقم الوظيفي، الاسم، الإدارة، القسم، المكتب، النوع، المصدر (`origin_label`)، من، إلى، أيام الطلب، الأيام في الفترة، الأيام التقويمية في الفترة، من الرصيد، الحالة، تاريخ التقديم، تاريخ القرار (E8). Totals: الطلبات، الموظفون، الأيام، الأيام المحسومة من الرصيد، الأعذار. Table: by type. The status filter is always said: without one the register shows the approved.

- [ ] **Step 1: Write the failing tests.** For both: the whole list in its order, filters in words, scoped, 403, a window too long refused with the page's message (422, no audit row). Monthly: every number equals the page's row for that person, and the totals the page's. Leave: `test_the_reason_is_not_in_the_file`; `test_a_request_after_midnight_keeps_its_day`; the summary equals the page's; someone who has since left is in the file, as on the page.
- [ ] **Step 2: Run.** Expected: FAIL. **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/Exports tests/Feature/Attendance tests/Feature/Leave`. Expected: PASS.

---

### Task 10: The documents, and the whole

**Files:** Modify `docs/API_DOCUMENTATION.md` (§8.1, §14, §15.7, §16.8, §24.5 the filters; §9 the event; §10; new §8.11 HR's home and §8.12 the Excel files), `postman/Alraqi-ERP.postman_collection.json` (the six requests; its variables untouched), `docs/START_HERE.md` (§2, §10; ERP-App's pull request 14 in place of "no pull request yet"), the spec (status, a §13 with E1–E8, §4.3's figures).

- [ ] **Step 1: Write them.**
- [ ] **Step 2: Check.** The six routes in `php artisan route:list` are in the document and in Postman; the JSON parses; the collection's `variable` block is byte for byte as before.
- [ ] **Step 3: The whole suite,** its folders in parallel parts. Expected: no failure. Pint on the files touched: clean.
- [ ] **Step 4: Look at the files.** The five, made from invented people in a test, opened and seen as pictures of both sheets: nothing cut, headings readable, one page wide. Deleted after.
- [ ] **Step 5: One fresh review of the whole change,** by a reviewer given this plan, the spec and the Review Focus. Critical and important findings are fixed test-first, the rest reported.
