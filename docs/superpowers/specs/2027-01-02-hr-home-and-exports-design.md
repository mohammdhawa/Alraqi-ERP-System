# HR's home and the Excel files (لوحة الموارد البشرية والتقارير) — design

> **Status: approved by the owner (2027-01-02), §12's calls included.** The backend is
> built (2027-01-02), and so are the dashboard's page and buttons; §13 says what each settled.
> Piece 5 of the HR module's ten. Source of the decisions:
> [`DECISION_ROUND_HR.md`](../../DECISION_ROUND_HR.md) (H21, H22), and the owner's two
> choices of 2027-01-02: each file holds a summary sheet and the full table (§6), and
> the export is a button on each list (§3).
> Points marked ⚙️ are the designer's calls, not the owner's answers; §12 lists the
> ones worth checking.

---

## 1. Intent

**What it is for.** HR starts the day from one page that says what needs them, in place
of opening six; and hands المدير العام figures without compiling them by hand. This is
the designer's reading, put to the owner on 2027-01-02 and not corrected.

**Who it is for.** HR's staff first. Whoever holds one of HR's permissions over some
units gets the same page for those units.

### 1.1 Goals

1. One page answers: how many are we, who came and left, what is ending, what is
   missing, what waits for HR, and who is not here today (H21).
2. Pressing a number opens the people behind it, and the two agree.
3. Any of the five lists becomes an Excel file that can be printed as it is and worked
   on as it is (H22).
4. Nobody learns from the page or a file what the system hides from them elsewhere.
5. Who took what out of the system, and when, is on record.

### 1.2 Non-goals

- Charts, trends and comparisons between months. H21 asks for today's figures.
- Calculated salaries: payroll is piece 10 (§6.3).
- Reports sent by email or prepared on a schedule. The owner set this aside on
  2027-01-02; it can be added on top of this.
- Files from other pages: papers, requests, warnings, evaluation, tasks.
- ⚙️ The employee app. Managers and HR read these on the dashboard.

### 1.3 Anti-goals

- **A number on the page that differs from the list it opens.**
- **A file with a salary or an ID number in the hands of someone who cannot see it on
  the screen.**
- **A "0 absent" at ten in the morning.**

---

## 2. What exists today

- The dashboard's first page is a set of links to modules. It has no numbers.
- Every list H22 names has its page and filters: employees, the monthly attendance
  report, the leave register, contracts, end of service.
- Contracts, papers, separations and requests each have their own counts, scoped to what
  the reader may see.
- "Absent today" lists only those **whose shift has ended**: 16:00 for the office.
  Before that it is empty.
- The employees list filters by one unit **without what is under it**, has no filter for
  employment type or hire date, and shows one status at a time.
- The server already writes Excel files (the import's report), from right to left.
- HR's own workbook has one report like this: headcount by division, and another with
  the salary total beside it.

---

## 3. Approaches

| | | Trade-off |
|---|---|---|
| **1. A button on each list** ← the owner's choice, 2027-01-02 | the file is what the filters on screen show | someone who wants all five visits five pages; HR's home links to each |
| 2. One reports page | choose the report, unit and period, then download | the rows are not seen first, and the filters are built twice |
| 3. Files prepared each month | they wait for HR, and never change | files with pay and ID numbers stay on the server, one copy for each reader's permissions |

---

## 4. HR's home

«لوحة الموارد البشرية», first under «الموارد البشرية» in the menu, at `/hr/home`. The
dashboard's first page gets a tile for it, and is otherwise as it is.

```
لوحة الموارد البشرية                         السبت 2 كانون الثاني 2027 · 10:05  ⟳

┌ الموظفون ──────────────────────────────┐ ┌ اليوم ─────────────────────────────┐
│ 185      منهم 2 موقوفان                │ │ حضروا                          148 │
│ التحق هذا الشهر 3 · غادر هذا الشهر 1   │ │ لم يسجّلوا بعد                   12 │
│                                        │ │ في إجازة                         9 │
│ الإدارة      مثبت متعاقد … المجموع     │ │ غائبون                           0 │
│ إدارة …        40     12       54      │ │ غابوا الخميس 31/12               4 │
│ إدارة …        22      3       25      │ └────────────────────────────────────┘
│ المجموع       120     41      185      │ ┌ ينتظر الموارد البشرية ─────────────┐
└────────────────────────────────────────┘ │ أوراق للمراجعة                   5 │
┌ العقود ────────────────────────────────┐ │ طلبات إدارية                     2 │
│ تنتهي قريباً 6 · منتهية 1 · بلا عقد 14 │ │ طلبات إجازة                      3 │
└────────────────────────────────────────┘ └────────────────────────────────────┘
┌ الأوراق ───────────────────────────────┐ ┌ ملفات Excel ───────────────────────┐
│ ناقصة 31 · منتهية 2 · تنتهي قريباً 4   │ │ الموظفون · الدوام الشهري · الإجازات │
└────────────────────────────────────────┘ │ العقود · المغادرون                 │
                                           └────────────────────────────────────┘
```

### 4.1 What each card says

| Card | Line | Counts | Opens |
|---|---|---|---|
| **الموظفون** | the total | everyone employed: نشط and موقوف; the suspended are also said apart | the employees list, «الحاليون» |
| | التحق هذا الشهر | `hire_date` from the 1st of this month to today. ⚙️ Someone who came back counts: their hire date is the return date | the list with those dates |
| | غادر هذا الشهر | last day of work from the 1st to today, and the service closed; with those who left with no reason on record | end of service, «مغلق», with those dates; those without a reason on their own line, when there are any |
| | the table | ⚙️ a row for each إدارة **with everything under it**, a column for each employment type; then those directly under الإدارة العامة, then «بلا وحدة». A type nobody recorded is «غير محدد» | a إدارة's row opens the list for it and what is under it |
| **اليوم** | حضروا | the daily board's `present` | the daily board |
| | لم يسجّلوا بعد | ⚙️ their shift has started and not ended, with no check-in, leave or excuse | the absence page, on that state |
| | في إجازة | approved leave and HR's excuses over today | the on-leave page |
| | غائبون | their shift has ended with no check-in | the absence page |
| | غابوا {day} | ⚙️ absences on the last day before today that the default schedule worked, named with its date | the absence page for that date |
| **العقود** | تنتهي قريباً · منتهية · بلا عقد | the contracts page's own counts | its tab |
| **الأوراق** | ناقصة · منتهية · تنتهي قريباً | **employees** with at least one, as the papers page lists them | its list, on that state |
| **ينتظر الموارد البشرية** | أوراق للمراجعة | what this reader may review | the review list |
| | طلبات إدارية · طلبات إجازة | ⚙️ undecided, and the step now is with whoever manages HR today | the requests page; and the general approvals list, on leave alone; each on «عند مدير الموارد البشرية» |
| **ملفات Excel** | five links | — | the five lists, where the button is |

- A line with 0 is shown, in grey. «لا شيء ينتظر» is an answer.
- **When HR has not yet said which papers are required, ناقصة says «لم تُحدَّد الأوراق
  المطلوبة بعد.»** and opens that page. A 0 would read as "everyone is complete". This
  is how it stands today (H5 is open).
- With HR's post vacant, the two request lines say «منصب مدير الموارد البشرية شاغر.»
- ⚙️ The four lines under اليوم are each their own page's count. They are not parts of
  one total: a suspended person can be on leave and is never expected to attend.
- «هذا الشهر» is the calendar month in the company's time. The page has no month picker:
  the lists behind it have dates.

### 4.2 Who sees what

- The page opens for whoever holds `hr.employees.view`, `hr.papers.manage`,
  `hr.contracts.manage`, `hr.separations.manage` or `hr.requests.view`. ⚙️ Attendance
  alone does not open it: that is every manager, and their pages are elsewhere.
- **Each line needs the permission of the page it opens**, and is left out without it. A
  card with no lines is not shown.

| Line | Permission |
|---|---|
| الموظفون, التحق, the table | `hr.employees.view` |
| غادر | `hr.separations.manage` |
| اليوم | `attendance.records.view` |
| العقود | `hr.contracts.manage` |
| الأوراق, أوراق للمراجعة | `hr.papers.manage` |
| طلبات إدارية | `hr.requests.view` |
| طلبات إجازة | `approvals.view` |

- Counts cover the units the reader's permission reaches, and no others. ⚙️ A card that
  does not cover the whole company says «ضمن وحداتك» beside its title, so that a part is
  never read as the whole.
- What a page hides from its reader about themself stays hidden in its count: their own
  end of service, and their own papers under review.

### 4.3 Reading it

- One request fills the page. It is read on opening and by ⟳; ⚙️ nothing polls.
- Nothing is stored or cached: the numbers are as of the time shown at the top.
- ⚙️ With 250 employees it answers in under a second on the development machine. The
  build measures it, and 1,000 as well: **0.4 s and 1.6 s** (2027-01-02, on SQLite, with a
  contract, a paper and a check-in for each person).
- If it fails, the page says so with «إعادة المحاولة», and the links to the five lists
  still work.

---

## 5. What the lists gain so that the numbers can open them

Additions only; every list answers as it does now without them.

| List | New filter |
|---|---|
| Employees | `employed=1` (نشط and موقوف) · `employment_type` · `hired_from`, `hired_to` · `with_sub_units=1`, which makes `department_id` take in what is under it |
| Absence | `state=not_yet`, for those whose shift is running. Without it, those whose shift has ended, as now |
| Administrative requests | `with_hr=1`: undecided, and now with HR's manager |
| General approvals list | `with_hr=1`, the same |

- On the employees page: the status choice gains «الحاليون», and there are two new
  fields, نوع التوظيف and تاريخ التعيين (من – إلى). ⚙️ **Choosing a unit there takes in
  what is under it from now on**, as on every other list. The server's own default does
  not change, so the app and the pickers see no difference.
- The absence page gains a switch: «غائبون | لم يسجّلوا بعد».
- The requests page and the approvals list gain a tick, «عند مدير الموارد البشرية».

---

## 6. The Excel files

### 6.1 The button

«تصدير إلى Excel» at the top of the five pages, for whoever can read the page. It exports
**what the page shows now: its tab, its filters and its order, all pages of it.** While
the file is being made the button waits and cannot be pressed twice. It is off while the
list is empty or a filter is not valid.

⚙️ **Whoever may read a list may export it. There is no separate permission.** The file
holds only what its reader can already open on the screen. That includes a unit's manager,
for their own unit.

### 6.2 The file

One `.xlsx`, right to left, named after the report and its period or day, such as
`الدوام-الشهري-2026-12-01-2026-12-31.xlsx`.

**Sheet 1, «الملخص»**, made to be printed on one A4 page:

- «شركة الراقي», the report's name, and the period; or «كما في» and the time.
- The filters in words, such as «الوحدة: إدارة المشاريع وما تحتها». With none: «بلا
  تصفية».
- Who exported it and when. ⚙️ If their permission does not cover the whole company:
  «ضمن الوحدات المسموحة لمُصدِّر الملف.»
- The report's totals (§6.4).

**Sheet 2**, named after the report: one heading row that stays in view, filter arrows on
every column, one row for each record, no merged cells and no totals row. ⚙️ It prints
sideways, as wide as one page, with the headings repeated. The employees file is too wide
for one page to be read: it prints on up to three side by side (§13).

- **Dates are real dates and numbers are real numbers**, so that Excel sorts and adds
  them. Staff, phone and ID numbers are text: as numbers they would lose their leading
  zeros.
- **No cell is ever a formula.** Text typed by an employee that begins with `=`, `+`, `-`
  or `@` arrives as text.
- Nothing is there by colour alone. An empty cell means the record has no value.
- The unit is three columns, الإدارة، القسم، المكتب, as in HR's workbook.

### 6.3 Salary and identity

- The ID number's column is in the file only for a reader with `hr.employees.viewIdentity`,
  and the salary columns only with `hr.employees.viewSalary`. Without it the column is
  **not there**, rather than empty.
- Where the permission reaches some of the rows, the other rows say «غير متاح لك» in
  those columns. ⚙️ An empty cell would say the person has no ID number. The
  reader's own row follows the same rule, as on the list.
- The salary columns are in the **employees file alone**. They are what the record holds
  today: the criteria the salary is worked out from, how it is set, the agreed amount, the
  Sham Cash account and the place of pay. ⚠️ **No calculated salary until piece 10.**

### 6.4 The five

| File | Columns | Totals on the summary |
|---|---|---|
| **الموظفون** | الرقم الوظيفي، الاسم، اللقب، اسم الأم، الجنس، تاريخ الميلاد ومكانه، الجنسية والجنسية الثانية، محافظة الأصل والإقامة، الحالة الاجتماعية وعدد الزوجات والأبناء والبنات، الهاتف والهاتف الثاني، البريد، العنوان، الخدمة العسكرية وتاريخ التسريح، المرحلة الدراسية والمؤهل والاختصاص وتاريخ التخرج، الإدارة، القسم، المكتب، المسمى، المدير المباشر، نوع التوظيف، مكان العمل، تاريخ التعيين، تاريخ انتهاء الخدمة، الحالة؛ ثم رقم الهوية؛ ثم أعمدة الراتب (§6.3) | the same table as HR's home: each إدارة by employment type; and by status |
| **الدوام الشهري** | الموظف ورقمه ووحدته، ثم أعمدة التقرير: الأيام المتوقعة، الحضور، الإجازة، العذر (المحسوم وغير المحسوم)، الغياب، المرفوض، انصراف مفقود، مرات التأخر ودقائقه، الانصراف المبكر ودقائقه، الإضافي ودقائقه، النقص ودقائقه، خارج الدوام، ساعات العمل، نسبة الحضور | the report's own totals, its working days, and the last day it counted |
| **الإجازات** | الموظف ورقمه ووحدته، النوع، عذر أم طلب، من، إلى، أيام الطلب، الأيام في الفترة، الأيام التقويمية فيها، من الرصيد أم لا، الحالة، تاريخ التقديم، تاريخ القرار | the register's own summary: requests, employees, days, from the balance; then by type |
| **العقود** | الموظف ورقمه ووحدته ومسماه ونوع توظيفه، حالة العقد، نوعه، من، إلى، ينتهي فعلياً، الأيام الباقية، نسخة موقعة أم لا، رأي المدير، ملاحظة الموارد البشرية | how many in each state |
| **المغادرون** | الموظف ورقمه ووحدته ومسماه، تاريخ التعيين، آخر يوم عمل، السبب، الشركة، الحالة، تاريخ العودة | how many for each reason, and for each إدارة |

- ⚙️ **The leave file leaves out the reason the employee wrote.** It can be medical, and a
  file travels further than a page. It stays on the request.
- Of the reader's own: the end-of-service date in the employees file, and the note and the
  manager's opinion in the contracts file, are empty, as the screen leaves them out. In the
  end-of-service file their own record is not there at all.
- «المغادرون» is the end-of-service page's file, whichever tab is open. Its name and title
  say the tab: «إنهاء الخدمة، بانتظار الاعتماد» is not a list of people who left.

### 6.5 On record

Each export writes one row in سجل التدقيق: «تصدير تقرير إلى Excel», with who, when, which
report, its filters, how many rows, and whether it had the salary and identity columns. It
has its own place in the audit page's filter, under HR's actions.

**The row is written before the file is sent. If it cannot be written, there is no file.**
The server makes the file for that press, sends it, and deletes its copy, also when
sending fails.

---

## 7. How it is built

- **HR's home** is `GET /api/hr/home`. It asks each module's existing service for its
  count, and holds no rule of its own: the day's figures come from attendance, contracts
  from the contracts list, and so on. A line without permission is absent from the
  answer, never 0.
- **Each export** is the list's address with `/export` after it, and takes the list's own
  query, checked by the same rules. The rows come from the same query as the page, without
  its paging, so that a filter added to a page later is in its file too.
- One shared writer makes every file from a report's name, filters, totals and columns.
  A column says its heading, its kind (text, date, number) and the permission it needs, if
  any. The five reports differ only in those lists.
- "With HR's manager" is one rule, in the approvals module, used by both lists and the
  home: pending, and the approver of the current step is the manager today of the unit
  coded as HR's.
- The absence page's rule stays where it is; `not_yet` is its second answer.
- The division table on the home and on the employees file is the same code.

**Parts**

1. **Backend:** the filters of §5, `GET /api/hr/home`, the writer, the five exports, the
   audit event, the API document.
2. **Dashboard:** HR's home, the new filters on four pages, the five buttons.

The backend goes out first or with the dashboard. ⚙️ No migration, no new permission, and
nothing to change in the app.

---

## 8. What can go wrong

| | What happens |
|---|---|
| A record changes between seeing the number and pressing it | the list is newer, and is right |
| A unit is moved or dissolved while the page is open | the next ⟳ shows it; an address with a dissolved unit says the unit is not there, as now |
| An export of a list that emptied meanwhile | a file with the headings, and a summary that says 0 |
| The period is longer than the page allows (92 days, 366 for leave) | refused with the page's own message |
| The session ended | the sign-in page, as everywhere; no file |
| The server fails midway | an error message and no file; never half a file |
| The same person presses twice in two windows | two files, two audit rows |
| A name holds characters a file name cannot | the file's name holds no person's name |

---

## 9. Testing

**Automated, the backend**

- Each count equals the `meta.total` of the address it opens, over a company with
  sub-units, suspended, returned, departed, unit-less and type-less people, and for a
  reader with one unit.
- Each line is absent without its permission; the page is refused without all five.
- The morning: at 10:00 غائبون is 0 and لم يسجّلوا بعد is not; at 16:01 they swap. On a
  Saturday the last day worked is Thursday; after a holiday, the day before it.
- Each file is read back: headings, kinds of cells, as many rows as the list, in its order.
- Without viewSalary or viewIdentity the headings are not in the file's text at all. With
  either over one unit, other units' rows say «غير متاح لك».
- A name beginning with `=` is a text cell.
- One audit row for each file, and no file when it cannot be written.
- The number of queries does not grow with the number of people.

**Automated, the dashboard:** the address each number opens; which cards and buttons show;
each page's filters reach its export.

**By hand:** the five files in Excel and printed; HR's home as HR, as the manager of one
unit, and in a narrow window.

---

## 10. What is left to the builder

Texts of hints and empty states in the style of the pages beside them, colours and icons,
column widths, and where the button sits on a narrow screen.

## 11. What this does not settle

- Which role holds `hr.contracts.manage`, `hr.separations.manage`, `hr.papers.manage` and
  `hr.requests.view`. **No role does today, so HR's home would show HR the employees and
  attendance, and little else, until they are given.**
- The required papers (H5), without which ناقصة has nothing to count.

## 12. Calls worth checking

1. ⚙️ **Whoever reads a list may export it**, a unit's manager included, for their own
   unit (§6.1). The other way is a permission for exporting, which HR would be given and
   managers would not.
2. ⚙️ The reason for a leave is not in the file (§6.4).
3. ⚙️ «لم يسجّلوا بعد» and the last day's absences, beside غائبون (§4.1).
4. ⚙️ On the employees page, choosing a unit takes in what is under it (§5).
5. ⚙️ HR's home does not open for a manager who holds attendance alone (§4.2).

## 13. What the build settled (2027-01-02)

1. **The whole workbook prints sideways** (E1). The Excel library sets the page once for a
   file, not for each sheet, so the summary is on sideways A4 too, one page wide.
2. **In the leavers' file, تاريخ التعيين is the start of the period that ended** (E2). Someone
   who came back carries their return date on their record. A leaving that was refused or
   cancelled, or is not closed yet, is placed in the period its last day falls in.
3. **A division is the unit just under الإدارة العامة**, whatever its level (E3), so nobody
   falls out of the table. People directly in الإدارة العامة have a row of their own.
4. **A dissolved division that still has people keeps its row, without a link** (E4): the
   lists refuse a unit that is gone.
5. **The file is made, and its copy on the disk deleted, before the first byte is sent** (E5).
6. **«عند مدير الموارد البشرية»** is an undecided approval whose turn is now of whoever
   manages the unit coded as HR (E6). One reassigned to someone else is not with HR.
7. **Joined and left count people, whatever happened since** (E7).
8. **Times become dates in the company's timezone** (E8), so a request sent after midnight
   keeps its day.
9. **The second sheet's name has `_` where the title has a space.** The library writes the
   name unquoted beside the repeated headings, where Excel takes a space for damage.
10. **A table too wide to be read on one page prints side by side.** Only the employees file is:
    three pages for its 49 columns, with the number and the name repeated on each. Long text
    wraps in its cell in all five.
11. **The audit row names nobody** (§6.5). It says that a person was searched for, not who,
    and for the end-of-service file it leaves out how many rows there were. Anyone who reads
    the audit log's values reads it, the person leaving included.
12. **Someone filtered by id is named on the summary only within the reader's units** (goal 4).
13. **A leaving that came to nothing belongs to the last period that had begun by its last
    day,** so a hire date is never after it. This puts item 2 exactly.

**The dashboard** (plan `erp-dashboard/docs/superpowers/plans/2027-01-02-hr-home-and-exports-dashboard.md`):

14. **The browser may read a file's name** (`config/cors.php`), so the five naming rules stay in
    the backend alone. Only an `attachment`'s name is used: a document is sent `inline` under
    its name in storage, and keeps its title instead.
15. **Choosing a unit on the employees page takes in what is under it,** and a tick, «هذه الوحدة
    وحدها», takes it out again. The row of those directly in الإدارة العامة opens with it on.
16. **Dates read «السبت 2027-01-02 · 10:04»,** as elsewhere in the dashboard.
17. **«عند مدير الموارد البشرية» is offered on «قيد الاعتماد» alone** on the requests page.
18. **While no required paper is set, ناقصة opens «الأوراق المطلوبة».**
19. **«مسح الفلاتر» on «الغائبون اليوم» leaves the switch where it is:** it says which list
    this is, and is not a filter of it.
