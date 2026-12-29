# Performance evaluation (وحدة تقييم الأداء) — design

> **Status: approved by the owner (2026-12-16).** Piece 1 is built
> (2026-12-16, branch `performance-foundation`); what its plan settled is §17.
> Source of the decisions: [`DECISION_ROUND_PERFORMANCE.md`](../../DECISION_ROUND_PERFORMANCE.md)
> (closed 2026-12-13; cited as P1…P16, or "the round §n"), and four answers
> given on 2026-12-16 (cited as D1…D4, §3). Where this document changes a
> decision of that round it says so. Points marked ⚙️ are the designer's own
> calls, not the owner's answers; §16 lists the ones worth checking.

---

## 1. Intent

**What it is for.** Every quarter, each employee gets one fair, documented
result built from eight weighted criteria: two are proposed by the system from
attendance and tasks, the rest are scored by people, with reasons. It measures
performance and gives the company statistics. **It has no effect on pay** (P14).

**Who it is for.** Managers at every level, who score and review; HR, who runs
the cycles, scores its own criteria and verifies; **المدير العام**, who approves
by the batch; every employee, who sees their result and may ask once for a
review.

### 1.1 Goals

1. One result per employee per quarter, explainable from stored figures and
   reasons, whatever changes afterwards.
2. Nobody is penalised for approved leave, a holiday, a missing source of data,
   or twice for one fault (the round §7).
3. One late manager cannot stop a division's results (D3).
4. An approved result changes only through a documented path.

### 1.2 Non-goals

- Pay, `distinction_grade`, incentives or promotions: never written here, and
  payroll never reads this module (P14). No automatic action follows a result
  except opening an improvement plan (P12).
- Self-evaluation and peer evaluation (360°) (the round §11.10).
- Monthly scores (P16).
- A PDF of the evaluation on the employee's file (P15).
- Training courses. A training *need* is a text field, collected in a report.
- A safety officer, a second named evaluator for criterion 04, and meeting
  punctuality, which has no source and is dropped from criterion 01.

### 1.3 Anti-goals

- **An employee reading their own scores or reasons by another door.** A unit
  head belongs to the unit they manage, so a plain subtree query would show them
  their own evaluation. Every read excludes the reader's own details (§10).
- **A result nobody can explain later.** Figures, weights and rules are stored
  with the evaluation, not recomputed.
- **A second attendance or task calculation.** The module reads
  `AttendanceDays` and `TaskPerformance`; it never counts for itself from the
  underlying tables.

---

## 2. Constraints

- Laravel module `app/Modules/Performance`, conventions of
  [`API_BUILD_STANDARD.md`](../../API_BUILD_STANDARD.md): thin controllers,
  services, form requests, resources, Arabic messages, `audit` middleware.
- Who manages whom is `ManagementChain`; who reaches which rows is
  `AccessScope`. No other walk of the tree.
- Dates are company dates (`AttendanceCalendar::timezone()`); `DevClock` moves
  them in local testing.
- Files through `AttachmentStore`; notifications through
  `SendPushNotification`, every type in `NotificationEventCatalogue`.
- Tests on SQLite `:memory:`; migrations must also run on MySQL. Pint clean.
- About 242 employees, four times a year: HR's entry and المدير العام's
  approval must work on lists, not one screen per person.

---

## 3. Decisions of this round (owner, 2026-12-16)

| # | Question | Answer |
|---|---|---|
| D1 | The minimum of days. 45 suits an office employee's ~75 scheduled days but is nearly all of a guard's ~45 | **A share: 60% of the employee's own scheduled days**, editable. Replaces P11.2's fixed 45, and equals it for office staff |
| D2 | Who in HR enters HR's scores, and who verifies | **Separate**: people given a permission enter; **HR's manager alone** verifies |
| D3 | The direct manager has not entered their scores by the deadline | **It passes to the higher manager**, who may enter them; the record says who did |
| D4 | How the route is built (§4) | **The module's own route**, not the approvals engine |

**A fact the owner gave on reading the first draft (2026-12-16):** مجلس الإدارة
is المدير العام and the managers of the إدارات; HR's manager is one of them. The
draft had left the board's members out, which would have left out every إدارة's
manager. Corrected in §7.1.

---

## 4. Approaches

| | Approach | Trade-off |
|---|---|---|
| **A — chosen** | The module runs its own steps, as tasks do, using the existing notifications, permissions and audit log | Return, take-over and batch are built as decided, and leave and documents are untouched. In exchange it has its own list of what awaits a decision, outside the general approvals screen |
| B | Extend the approvals engine with returns and batches | One engine for all, perhaps useful to documents later. But it changes what leave, shift swaps and documents stand on, and score entry stays outside it anyway |
| C | Keep the engine; every return opens a new request | No engine change. But one evaluation's history is spread over several requests, and the engine allows one approval per subject |

The round's §5 assumed the engine. The engine cannot return a request for
correction or decide a batch, which is why the owner was asked again.

---

## 5. Concepts

| Term | Meaning |
|---|---|
| **Cycle** (دورة) | One calendar quarter's evaluation, for the whole company or for chosen units (the pilot, §11.9) |
| **Starting entry** (بدء التقييم) | HR's act after the quarter ends. It fixes who is evaluated, by whom, and by which rules |
| **Manager's part** | Criteria 03, 04, 05, 07, 08 and the manager's score of 02 |
| **HR's part** | Criteria 01 and 06 and HR's score of 02 |
| **Evaluator** | Who is asked for the manager's part: the employee's manager |
| **Batch** (دفعة) | One إدارة's evaluations in one cycle, approved together by المدير العام |
| **Not issued** (لم يصدر تقييم) | The employee has no result for the quarter, with the reason recorded |

### 5.1 The criteria

| | Criterion | Weight | Scored by | Source or evidence shown |
|---|---|---|---|---|
| 01 | الالتزام بالدوام | 15 | System proposes, HR confirms | Attendance of the quarter (§8.1) |
| 02 | السلوك المهني | 10 | Average of the manager's and HR's scores (P8) | Warnings of conduct types |
| 03 | المهام والإنتاج | 30 | System proposes, manager confirms (P1) | Tasks of the quarter (§8.2) |
| 04 | جودة العمل | 15 | Manager | Returned tasks |
| 05 | الكفاءات الشخصية | 10 | Manager | Notes |
| 06 | تقييم الموارد البشرية | 5 | HR | Documents sent to the employee and their state |
| 07 | التعاون | 5 | Manager | Notes |
| 08 | السلامة | 10 | Manager; «غير متاح» with a reason for office work (P5) | Warnings of safety types |

The eight criteria and who scores each are fixed in code. Weights are data.
A document the employee **refused** is shown in 06 as evidence and never counted:
refusing with a reason is their right.

---

## 6. Templates and rules

**Template.** A name, its job titles, and dated versions of eight whole-number
weights summing to exactly 100 (0 leaves a criterion out). One template is
seeded, the default, with the weights above (P7). An employee takes the template
of their job title, else the default. A job title belongs to at most one.

**Rules**, one set for the company (P3), also in versions:

| Rule | Default |
|---|---|
| Attendance thresholds (§8.1) | the P3 table |
| Task thresholds (§8.2) | 95 / 85 / 70 / 50 |
| Minimum share of scheduled days | 60% |
| Minimum share of weights scored | 60% |
| Days to enter scores | 10 |
| Days for the higher manager's review ⚙️ | 5 |
| Days to ask for a review | 7 |

All day counts are calendar days. The bands (§9.3) are fixed in code (P6).

**Versions go by quarter** ⚙️. Each version names the quarter it takes effect
from and holds until the next. It can be changed until a cycle that uses it has
started entry, and never after. The seeded versions hold from the first quarter
on. Thresholds are validated: in order, with no gap between two scores.

---

## 7. A cycle's life

```
 open ──(quarter over; HR starts entry)──► entry ──(last evaluation settled)──► completed
```

1. **Open.** HR creates the cycle: year, quarter, and the units it covers (none
   chosen = the whole company; a chosen unit brings its subtree). One per
   quarter. It can be edited or deleted until entry starts. Notes (§11.1) and
   the monthly board (§13) work without a cycle.
2. **Start entry.** Refused before the quarter's last day has passed. The screen
   first lists what HR should settle: check-outs still missing, warnings without
   a type, employees without a unit or filed under مجلس الإدارة while managing
   none. It warns; it does not block. Then one
   evaluation is created per person (§7.1) and evaluators are notified.
3. **Entry** runs for the rule's days. HR may extend it for one إدارة, or for
   all, with a written reason.
4. **Completed** by itself when every evaluation is published or not issued.
   Reopening one (§11.6) does not reopen the cycle.

### 7.1 Who is evaluated, and by whom

**In the cycle:** every employee employed for any part of the quarter whose unit
**on its last day** (or on their last day of work, if they left) is in the
cycle, by `employee_assignments`. With no posting for that day, or one naming no
unit, their present unit stands in (§17, F6). Someone who left counts only with
a last day of work recorded (§17, F7).

**A manager is placed in the unit they manage**, not the one they are filed in
⚙️. The managers of the إدارات are the board's members, and some may be filed
under مجلس الإدارة (`BOD`). Each counts with their own إدارة: in the pilot's
units, the batch and the reports. Wherever this document says an employee's
unit, that is the unit meant.

**The only person not evaluated** is المدير العام. The other board members are
evaluated by المدير العام, as heads of units directly below that post.

مجلس الإدارة is not a step in any chain: nobody is evaluated, reviewed or
approved by it, even if a manager is ever recorded on that unit. Someone filed
there who manages no unit is a filing mistake by the owner's description: they
are evaluated by المدير العام, and HR sees them in the settle-first list.

**Created and closed at once as not issued**, with the reason: below the minimum
share of days; **suspended** when entry starts ⚙️; no unit, or nobody above them.

**The evaluator** (P13) is the manager `ManagementChain` gives for that unit on
the day entry starts. The round's §5 spoke of fixing this at opening; P13's
answer, the manager at closing, governs. A unit head's evaluator is therefore
the next head up, and a vacant post climbs. Once fixed it stands; if that person
leaves or cannot act, the deadline rule (§9.5) covers it.

### 7.2 The minimum share of days (D1)

Over the days the person was employed in the quarter:

```
share = (scheduled − on approved leave or excused) ÷ scheduled
        × (calendar days employed ÷ calendar days in the quarter)
```

Below the rule's minimum, or with no scheduled day, no evaluation is issued.

- Unexcused absence is **not** subtracted: it lowers criterion 01, and must not
  become a way out of being evaluated.
- A new employee is measured against the whole quarter (the second factor).
  Someone with no hire date on file is taken as employed throughout ⚙️.
- For office staff 45 days of 75 is 60%. For a guard it is about 27 of 45.

---

## 8. The two proposed scores

A proposal is recomputed on every read until its part is submitted. Then the
figures, the proposal and the final score are stored together. If the figures
have moved since, the verifier sees both and may return the evaluation.

### 8.1 Criterion 01, from attendance

Read from `AttendanceDays`, from the **later** of the quarter's start and
`hire_date` to the earlier of its end and `termination_date`. ⚠️ Attendance does
not know the hire date: without this clipping, the days before a person was
hired read as absences.

- **Absences:** days `Absent` or `Rejected`. Leave, excuses, holidays and days
  off are not absences. A guard's missed duty is three.
- **Lateness and early leaving** (P2): each late arrival and each early
  departure past the shift's grace counts one; one day may count both.
- **A missing check-out** that HR has not corrected counts as one early
  departure ⚙️, once per duty (not once per day of a guard's three).

| Score | Absences | Late or early |
|---|---|---|
| 5 | 0 | 0–2 |
| 4 | 1 | 3–5 |
| 3 | 2 | 6–9 |
| 2 | 3–4 | 10–15 |
| 1 | 5 or more | 16 or more |

The **lower** of the two columns' scores. HR confirms it, changes it with a
reason, or marks it «غير متاح» with one. Someone without an active account
cannot record attendance: nothing is proposed, and HR must decide ⚙️.

### 8.2 Criterion 03, from tasks

`TaskPerformance::summarise()` over the quarter, with `evidence()` beside it.
Ratio 95% or more → 5; 85 → 4; 70 → 3; 50 → 2; below → 1. A late task counts
half.

- Fewer than 3 counted tasks: «غير متاح» automatically, and not changeable (T4
  of the tasks round).
- Otherwise the manager confirms, or changes the score with a reason (P1). It
  cannot be marked «غير متاح».
- Tasks submitted and still awaiting review are shown first, with a warning:
  they count as not done until someone reviews them.

---

## 9. Scoring and the route

### 9.1 A score

- A whole number 1–5. Its reason is compulsory for 1, 2 and 5 (the round §4),
  for any change to a proposed score, and for «غير متاح».
- Confirming a proposed score as it is needs no reason: its figures are one ⚙️.
- The evaluator may also fill «احتياج تدريبي» (free text, optional).
- During entry each party sees only its own part: a manager does not see HR's
  score of 02 before giving theirs. Those who hold a later step see everything.
- Drafts are saved; only submission is checked.

### 9.2 The result

```
result = Σ (score ÷ 5 × weight) ÷ Σ weights scored × 100     one decimal, half up
```

Criterion 02 is the average of its two scores (3 and 4 give 3.5). If one side
marks it «غير متاح», the other's score stands alone ⚙️; if both do, it leaves the
calculation. A criterion nobody has scored yet is not «غير متاح»: its part
cannot be submitted.

**If the weights scored are under the minimum, no result is issued.** Exactly
60% passes: an office employee with too few tasks (03 and 08 out) still gets a
result.

### 9.3 The band (P6), read from the rounded result

ممتاز ≥ 90 · جيد جداً ≥ 75 · جيد ≥ 60 · مقبول ≥ 50 · خطة تحسين < 50.

### 9.4 The steps

```
 entry ─────────► review ─────► verification ─────► approval ─────► published
 manager + HR     higher        HR's manager        المدير العام
   ▲              manager                           (by إدارة)
   └───────────────── returned, with a reason ──────────┘
```

1. **Entry.** The two parts are filled side by side and submitted separately.
   When both are in, it moves on.
2. **Review.** The manager above whoever submitted the manager's part (H1).
3. **Verification.** HR's manager checks that it is complete and documented.
   An evaluation under the minimum weights ends here, as **not issued**, unless it
   was published before (H10).
4. **Approval.** المدير العام approves a إدارة's batch.

**Who holds a step is read from the tree each time, never stored** ⚙️, as a
task's reviewer is: when a post changes hands, what waits passes to the new
holder. Who acted is stored.

**Nobody is asked twice running, and nobody passes their own evaluation:**

| Case | What happens |
|---|---|
| The higher manager is المدير العام | No review step: they decide at the end |
| The higher manager is HR's manager | No review step: verification is the same person |
| The evaluator is المدير العام (the managers of the إدارات, the other board members) | No review step: entry, verification, then approval |
| The evaluator is HR's manager (their own direct staff) | No review step; they verify HR's part, which others entered, and المدير العام approves |
| **HR's manager is the one evaluated** ⚙️ | المدير العام enters both parts, with one score for 02; no review or verification |
| HR's manager post is vacant | No verification: the batch goes to المدير العام, who closes what is not issued |

**HR's part** is entered by holders of `performance.evaluations.score`, within
the grant's scope. ⚙️ They
may not enter it for themselves, nor for someone whose manager's part they give.
HR's manager may not enter it at all, since they verify it (D2). At least two
people therefore need the permission.

**Returning.** Any of the last three steps may return an evaluation with a
written reason, naming the manager's part, HR's, or both. A part not named stays
submitted. Once resubmitted it goes through every step again ⚙️, since the
result may have changed. A part returned may be resubmitted by whoever entered
it or whoever may enter it now; §9.5's days start again. Reviewers do not edit
scores; they return them.

### 9.5 Deadlines

- **The manager's part (D3).** A reminder two days before. After the deadline
  the next manager up is notified and may enter it, as may any manager above
  them ⚙️ (who exactly: G11). The direct manager still can, until someone submits. The record names
  who did, and the review step follows from **that** person.
- **HR's part:** a reminder to its scorers; once late, daily to HR's manager.
- **Review** ⚙️: after its days, HR's manager may move the evaluation on, with a
  written reason recorded on it.
- Verification and approval have no deadline; a daily digest says what waits.

### 9.6 The batch

- Its إدارة is the employee's unit (§7.1), or the unit above it, at the level
  «إدارة» (`DepartmentLevel::Division`). An إدارة's manager is in their own
  إدارة's batch. Staff placed directly in الإدارة العامة form
  their own batch.
- It reaches المدير العام when **all** its evaluations are verified or not
  issued, leaving aside those returned from approval and those reopened (H8).
- They see each result and band, and how the bands are spread beside last
  quarter's, and may open any evaluation. They may take out individual
  evaluations and return them, then approve the batch. The rest are published
  at once; a returned one comes back later in a supplementary batch ⚙️.
- Approval, for each evaluation: keep the approved version (§11.6), call
  `TaskLocks::lockThrough(employee, the quarter's last day)`, publish, and open
  an improvement plan if the result is under 50. The batch commits as a whole;
  notifications follow the commit.
- Tasks of someone whose evaluation was not issued are not locked then; their
  next approved quarter locks them.

---

## 10. Who sees what

| Who | What |
|---|---|
| **The employee** | Result and band of their published evaluations, and the final outcome of their review request (P15). Nothing before publication. No scores, reasons, notes, proposals or annual result |
| **The evaluator** | The part they entered, until publication |
| **Every manager above the employee** (decision 14), the evaluator included | Published evaluations of their units in full; unpublished ones only when a step is theirs |
| **HR** (`performance.evaluations.view`) | Everything, within the grant's scope. While an evaluation is in entry, whoever may come to enter a part of it sees no scores (H7) |
| **HR's manager** | Everything, by position (H6) |
| **المدير العام** | Everything |

**Nobody reads their own details**, whatever they hold: for themselves they are
the employee of the first row, in lists, reports and the API alike. Scores,
reasons and note bodies are redacted from the request audit log, as passwords
already are ⚙️; the module's own event log keeps the full history.

A leaver's evaluation is approved and counted in reports but not published to
them.

**Permissions** (seeded into no role; the deploy adds them):

| Permission | For |
|---|---|
| `performance.templates.manage` | Templates and rules |
| `performance.cycles.manage` | Cycles, starting entry, extending it |
| `performance.evaluations.score` | Entering HR's part |
| `performance.evaluations.view` | Reading evaluations |
| `performance.reports.view` | Reports and the monthly board beyond one's own units |
| `hr.warning_types.manage` | Warning types |

Evaluating, reviewing, verifying and approving follow **position**, not a
permission, as with documents and tasks. So two names proposed in the round's §9
are dropped: `performance.evaluations.verify` and `…approve`. HR's manager is
the manager of the unit in `config('leave.hr_unit_code')`; المدير العام is the
manager of the root. The system administrator's bypass opens screens, not steps.

---

## 11. Around the evaluation

### 11.1 Notes (P13)

Any manager over an employee writes dated notes during the quarter, with files.
They are evidence for whoever evaluates. They are never shown to the employee,
and never edited or deleted. A manager of a unit the employee was in **during
that quarter** (`employee_assignments`) may add notes until the manager's part
is submitted; that is how a former manager speaks. A note belongs to the quarter
of its date, this one or the one before (G14).

### 11.2 Publication and «اطّلعت»

The employee is notified that a result is out; the push does not carry the
result. «اطّلعت» records the date and nothing else: it waives no right.

Someone whose evaluation was not issued sees «لم يصدر تقييم عن هذا الربع» in
their list, without a push ⚙️, and has nothing to ask a review of.

### 11.3 A review request (P12)

Within 7 days of publication, once per evaluation, with a written reason.

1. The manager above whoever submitted the manager's part, **even where §9.4
   skipped their step** (so it may be المدير العام or HR's manager), sees the
   whole evaluation and either upholds it or changes scores, **of either
   part**, each with a reason. Where المدير العام was the evaluator, it is them.
2. HR's manager confirms, and it is final; or sends it back to that manager with
   a note. Where one person is both, or the request is HR's manager's own, one
   decision is enough.

The result may rise or stay, **never fall** ⚙️: asking for a review must not be a
risk. There is no second approval by المدير العام. The employee is told the final
result and band. A change makes a new version (§11.6); the old one is kept.

### 11.4 The improvement plan (P12)

A published result under 50 opens a plan for the employee's manager, who must
put at least one task in it. They are **ordinary tasks** created through
`TaskCreation`, carrying the plan's id and the label «ضمن خطة التحسين». They
count in criterion 03 like any other.

- **The plan's period** ⚙️ ends with the quarter after the one evaluated, or
  with the one after that if fewer than 30 days remain at publication. Its
  tasks are due within it.
- The employee's manager is whoever manages them today (H12).
- Plans without a task are listed for HR, and their managers reminded.
- The plan closes at its end, showing its tasks' results; no further judgement.
- If a reopening brings the result under 50, a plan opens then. If a review or a
  reopening lifts it to 50 or more, the plan
  is cancelled and its tasks stay ordinary tasks.

### 11.5 The annual result

The average of the year's published quarters, one decimal, with the same bands,
always beside «من N أرباع». In reports only (the round §5).

### 11.6 Versions and documented reopening

Every approved result is kept as a version: scores, reasons, figures, weights,
rules and names. **Reopening** is the only way to change an approved evaluation
other than a review request. HR's manager ⚙️ opens it with a written reason
(المدير العام for HR's manager's own), and it runs the whole route again, ending
in a supplementary batch, with the entry days starting again. Until then
everyone, the employee and the reports included, reads the last approved
version; the evaluation's own row holds the work in progress. The employee is notified then, and may ask for a review if they have not
used that right. Locked tasks keep their locked results.

An evaluation closed as **not issued** may be reopened the same way, after a
leave is corrected or a suspension lifted, say. It is refused if the reason,
read again, still applies (H16).

### 11.7 Warning types (P9)

`warning_types`: name, criterion (دوام / سلوك / سلامة), active. HR fills the
list; none is seeded, since the company's types are HR's to give. A new warning
must have a type. Existing warnings keep their text, and HR classifies them.

Conduct warnings appear as evidence under 02 and safety ones under 08. **An
attendance warning appears under neither**: its days are already in 01. A
warning never changes a score by itself. The evaluator sees the type, date and
letter number, with or without `hr.warnings.view`.

### 11.8 Notifications

| Type | To | When |
|---|---|---|
| `performance.entry_started` | evaluators, HR's scorers | entry starts: one each, with the count |
| `performance.entry_due_soon` | those with parts missing | two days before the deadline |
| `performance.entry_passed_up` | the next manager up | the deadline passed (D3): one each, with the count |
| `performance.hr_entry_late` | HR's manager | every working day while any of HR's parts is late (§9.5; G15) |
| `performance.returned` | who entered the part | returned, with the reason |
| `performance.awaiting_decision` | reviewer, HR's manager, المدير العام | **one daily digest**, never one per evaluation |
| `performance.published` | the employee | published, or republished |
| `performance.review_requested` | who decides it | requested, or sent back |
| `performance.review_decided` | the employee, the evaluator | decided |
| `performance.plan_opened` | the employee's manager | opened; a reminder while it is empty |

`performance:daily` sends the dated ones at 08:00 company time, beside the
tasks' reminders, skipping a person's non-working day.

### 11.9 The pilot

The first real cycle covers the pilot's units only, for the first **full**
quarter after the pilot starts (the round §10). Weights and thresholds are then
reviewed, and new versions take effect from the next quarter.

---

## 12. Data model

| Table | Holds |
|---|---|
| `performance_templates` | name, is_default |
| `performance_template_job_titles` | template, job title (unique) |
| `performance_template_versions` | template, `effective_from` = the quarter's first day (unique per template; F3), the eight weights, created_by |
| `performance_rule_versions` | `effective_from` = the quarter's first day (unique; F3), thresholds json, the two minimums, the day counts, created_by |
| `performance_cycles` | year and quarter (unique), starts_on, ends_on, status, entry_started_at, entry_due_on, rule version |
| `performance_cycle_units` | cycle, department |
| `performance_cycle_extensions` | cycle, department null, new due date, reason, by |
| `performance_evaluations` | cycle and employee (unique pair); unit, إدارة and job title at closing; template version; evaluator; status; `whole` (one part only, G7); each part's submitted_by and submitted_at; since when the current step has waited; weights scored, result, band; not-issued reason; training need; its own entry deadline; `supplementary` (H8) |
| `performance_scores` | evaluation, criterion and party (manager / hr), a unique triple; proposed, score, not_available, reason, figures json, entered_by |
| `performance_evaluation_versions` | evaluation, number, snapshot json, result, band, origin (approval / review / reopening), approved_by, approved_at, acknowledged_at, withdrawn_at |
| `performance_events` | evaluation, actor, type, data json, created_at: the history shown in it |
| `performance_review_requests` | evaluation (unique), reason, the manager's decision and reason, HR's confirmation, dates |
| `performance_notes` | employee, author, body, noted_on; files by morph |
| `performance_improvement_plans` | evaluation (unique), employee, opened_on, ends_on, status |
| `warning_types` | name, criterion, is_active; with `employee_warnings.warning_type_id`, null |
| `tasks.improvement_plan_id` | null, FK |

Evaluation status: entry 1, review 2, verification 3, approval 4, published 5,
not issued 6. A batch is a query, not a row ⚙️; its approval is an event on each
evaluation sharing one batch id. Every act locks the evaluation's row first.

---

## 13. Reports and the monthly board

| Report | Content |
|---|---|
| Individual | One employee's evaluations, criterion by criterion, with attendance |
| Between periods | One employee or unit across quarters and years |
| Unit indicators | Average result, spread of bands and average per criterion, by unit and subtree |
| Attendance | The quarter's attendance figures, by unit |
| Top performers | Band ممتاز, by period and unit |
| Company | All of it, totalled; evaluated and not issued, with the reasons |
| Tasks planned and done | From `TaskPerformance` |
| Training needs | The texts entered, by unit |

Results come from current approved versions only. On screen only ⚙️: the system
has no report export today, and none was asked for.

**The monthly board** (P16): per employee for a month, attendance figures and
task counts, **no scores**. Read live.

Managers see reports and the board for their units; `performance.reports.view`
widens that by its scope. An employee is placed in a quarter's report by their
unit at its closing, and on the monthly board by their current unit.

---

## 14. Screens and API

**Dashboard.** Templates and rules · cycles, with starting entry, the
settle-first list and progress by إدارة · HR's entry as a **grid** (one row per
employee: 01 to confirm, 02, 06), with the figures one click away · the
manager's entry · awaiting my decision · المدير العام's batches · review
requests · improvement plans · reports · the monthly board · my evaluations ·
warning types, and the warning form's new list.

```
 تقييم الربع الأول 2027 · إدارة الأمن والحماية            المهلة: 10 نيسان
 ─────────────────────────────────────────────────────────────────────
 03 المهام (30)     المقترح 4   14 من 16 في موعدها      [4]  تعديل بسبب
 08 السلامة (10)                                        [غير متاح ▾] السبب…
 …
 [حفظ مسودة]                                            [رفع التقييم]
```

**App** (`alraqi-erp-app`). The employee: «تقييمي» with result and band,
«اطّلعت», and asking for a review. Managers: entry, review, notes and review
requests, and a home card for what awaits them, from `/api/me/summary`. Setup,
HR's grid, batches and reports are the dashboard's only ⚙️.

**API**, under `/api/performance` unless noted:

| Path | What |
|---|---|
| `/templates`, `/templates/{t}/versions`, `/rules` | Setup |
| `/cycles`, `/cycles/{c}/readiness`, `…/start`, `…/extensions` | Cycles |
| `/evaluations?view=to_enter\|hr_entry\|awaiting_me\|unit` | Lists, paginated and filtered |
| `/evaluations/{e}` | One, cut to what the caller may see (§10) |
| `/evaluations/{e}/parts/{manager\|hr}`, `…/submit` | Draft and submit |
| `/evaluations/{e}/pass`, `…/return`, `…/reopen` | The steps |
| `/batches`, `/cycles/{c}/batches/{division}/approve` | المدير العام |
| `/evaluations/{e}/review-request/decide`, `…/confirm`, `…/send-back` | §11.3 |
| `/plans`, `/plans/{p}/tasks` | §11.4 |
| `/notes`, `/reports/{report}`, `/monthly` | |
| `/api/me/evaluations`, `…/{e}/acknowledge`, `…/{e}/review-request` | The employee (H17) |
| `/api/hr/warning-types` | §11.7 |

---

## 15. Pieces and order

Each has its own plan, tests and review. Pieces 1–4 are the backend.

| Piece | Content |
|---|---|
| 1 — Foundation | Warning types; templates, rules and their versions; cycles; starting entry with inclusion, the share of days and evaluators; permissions |
| 2 — Entry | Both proposals; parts, reasons, «غير متاح»; result and band; notes; deadlines and take-over |
| 3 — Route | Review, verification, return, batches, publication, locking tasks, versions, review requests, reopening, improvement plans, notifications |
| 4 — Reports | The eight reports, the annual result, the monthly board |
| 5 — Dashboard | §14; and a new warning must then take a type from the list (§17, F1) |
| 6 — App | §14 |

**Tests that matter most:** an إدارة's manager filed under `BOD` and one filed in
their إدارة, treated alike; a guard, an office employee and a mid-quarter hire
side by side through §7.2 and §8.1; every row of §9.4's table; a manager, a
scorer and HR's manager each asking for **their own** evaluation by every route;
a result that does not move after the rules, a leave or the tree change; two
people submitting or approving at once; a full quarter end to end on `DevClock`.

**Before the first real cycle:** HR gives the warning types; at least two people
hold `performance.evaluations.score`; HR's manager and المدير العام have
accounts; the job descriptions are written (the round §10).

**Left to the builder:** class names and layout, indexes, query batching, the
wording of messages, and screen details within §14.

---

## 16. Calls to check (the designer's, not the owner's answers)

1. Nobody scores or verifies themselves, and HR's manager is evaluated wholly by
   المدير العام (§9.4).
2. A guard's missed duty is three absences (§8.1).
3. A manager counts with the unit they manage, wherever they are filed, and
   someone suspended when entry starts is not evaluated (§7.1).
4. A missing check-out left uncorrected counts as one early departure (§8.1).
5. A returned evaluation passes through every step again (§9.4).
6. The higher manager has 5 days to review; after that HR's manager may move it
   on with a reason (§9.5).
7. المدير العام may return some of a batch and approve the rest (§9.6).
8. HR's manager alone may reopen an approved evaluation (§11.6).
9. A review request never lowers a result (§11.3); the improvement plan's period
   (§11.4).
10. Batches, HR's entry and reports are on the dashboard only (§14).

---

## 17. Settled in the plans

Piece 1, 2026-12-16 (`docs/superpowers/plans/2026-12-16-performance-foundation.md`).

- **F1** — A new warning takes a type from the list **or** free text until the
  dashboard's form has the list (piece 5), then the type is compulsory. With a
  type, the warning keeps the type's name as it was that day, and takes the new
  one's if HR corrects the type. Without one it is
  unclassified and shows in the settle-first list. **Compulsory since dashboard
  part 1 (2026-12-18):** a new warning must take a type; an old unclassified one
  may still be edited without one.
- **F2** — Deleting a warning type that was used retires it instead. A retired
  type is not for new warnings.
- **F3** — A version's quarter is stored as that quarter's first day. The seeded
  versions, and a new template's first, hold from 2000-01-01.
- **F4** — A version may be added, edited or deleted only while no cycle starting
  on or after its day has started entry. The first version is never deleted.
- **F5** — The default template is never deleted and takes no job titles, since it
  serves every title no other template names. A template an evaluation used is
  not deleted.
- **F6** — A person's unit is, in order: the unit they manage now, if their
  unit has not changed since their last day in the quarter; that day's posting's
  unit; their present unit, when no posting names one for that day. So
  a transfer after the quarter changes nothing, and giving a unit to someone who
  had none settles it.
- **F7** — Someone who left counts only with a `termination_date`: a deletion is
  also how HR corrects a wrong number, so it proves no departure. منتهي الخدمة
  without a date is in no cycle, and shows in the settle-first list; so does
  someone still نشط whose last day of work has passed.
- **F8** — The share is compared in whole numbers, so exactly the minimum is
  enough; the stored percentage is for display.
- **F9** — One reason for an evaluation not issued, the first that applies:
  suspended, no manager, not enough days.
- **F10** — Readiness also says when the post of المدير العام or of HR's manager
  is vacant.
- **F11** — An extension only lengthens. A division's deadline is the latest of the
  cycle's and every extension for it or for all. Since nothing shortens one, an
  extension reaches 60 days from today at most.
- **F12** — Nothing is notified and no score permission is seeded until the piece
  that uses it.
- A cycle in which nobody is to be evaluated is complete as soon as it is started.

Piece 2, 2026-12-17 (`docs/superpowers/plans/2026-12-16-performance-entry.md`).

- **G1** — When both parts are in, the evaluation stays in entry with its result
  stored; piece 3 adds the step that moves it on. Until then nobody is shown the
  result.
- **G2** — An excused or leave day the person came to anyway counts neither late,
  early nor a missing check-out; nor does a day off.
- **G3** — A duty with no check-out counts in the quarter its check-in belongs to,
  not again in the next when a guard's three days cross the two.
- **G4** — "Cannot record attendance" (§8.1) means no active account now and no
  accepted check-in in the period, so a leaver's recorded days still give a
  proposal.
- **G5** — Tasks are read over the days the person was employed in the quarter.
- **G6** — A criterion weighing 0 is asked of nobody. A part left with none is not
  asked for, and entry is complete without it.
- **G7** — HR's manager's own evaluation has one part: the manager's, with all
  eight criteria and one score for 02. It is marked when entry starts, so a later
  change of post does not reshape it.
- **G8** — A proposed score is confirmed by sending it; nothing is filled in
  silently. If the figures moved meanwhile, submission asks for a reason or the
  new score; a reason written against the older proposal does not pass until the
  score is saved again.
- **G9** — 03 under three counted tasks is stored «غير متاح» by the system whatever
  the draft held. «غير متاح» is open, with a reason, to every other criterion.
- **G10** — One draft per part, shared by whoever may enter it; the last save
  stands. A submitted part is closed until piece 3 can return it.
- **G11** — A late manager's part may be entered by whoever manages a unit whose
  subtree holds the evaluation's unit, above the evaluator; if the evaluator
  manages none over it now, by any manager over it. Never the employee. An
  extension that moves the deadline past today closes it again.
- **G12** — Nobody enters both parts of one evaluation (but G7's), and HR's part is
  closed to every manager over the person, so that nobody who may come to enter
  the manager's part has read HR's score of 02. The system
  administrator's bypass enters nothing: a scorer needs an ordinary account with
  `performance.evaluations.score`.
- **G13** — Readiness also lists those whose HR part nobody may enter, such as the
  only scorer, or those the only scorer manages.
- **G14** — A note belongs to the quarter of its date: this quarter or the one
  before, until that quarter's manager's part is submitted. Whoever may read the
  manager's part reads that quarter's notes and their files there.
- **G15** — A dated notification goes on the person's first working day in its
  window, worked out from the dates with nothing stored. HR's daily one has its
  own type, `performance.hr_entry_late`. Whoever entered HR's part is passed over
  for the manager's.

Piece 3, 2026-12-17 (`docs/superpowers/plans/2026-12-17-performance-route.md`). It
ends G1: an evaluation moves on as soon as both parts are in.

- **H1** — **Who reviews:** the first manager up the tree above the one who
  submitted the manager's part; if that person manages none of those units now,
  the first manager over the employee. Never the employee, nor whoever submitted
  either part. A post whose holder has no active account is climbed past. If it
  lands on المدير العام, HR's manager or nobody, there is no review step.
- **H2** — **A post that changes while an evaluation waits:** the new holder has
  it at once. If the step no longer applies, the evaluation moves on that morning
  (`performance:daily`). An evaluation of someone who has since become المدير
  العام is closed «لا مدير له في الهيكل»; if a result of theirs stands, the
  reopening ends there and that result stays.
- **H3** — **HR's manager post vacant** means nobody on it. A closed account is
  not a vacancy: verification waits, since skipping it silently would be worse.
- **H4** — **Returning** takes the submission off the named part and keeps its
  scores as the draft. It may be submitted again by the one who submitted it (for
  HR's part, only while they still hold the permission) or whoever may enter it
  now. Its own deadline is today + the entry days, if later than the division's.
- **H5** — **The overdue review** (§9.5): from the day after its days end, HR's
  manager may pass it on with a reason; the reviewer still can until someone does.
- **H6** — **HR's manager sees every evaluation by position**, without
  `performance.evaluations.view`: they verify and reopen all of them.
- **H7** — **While an evaluation is in entry,** anyone who may come to enter a
  part — its evaluator, a manager over the person (المدير العام included), one of
  HR's scorers — sees which parts are in, and no scores outside their own part,
  even with the view permission. Drafts are shown to nobody else.
- **H8** — **A batch is ready** when none of its evaluations is before approval,
  leaving aside those المدير العام returned and those reopened: these are
  *supplementary*, and are approved as they arrive.
- **H9** — **Approving sends the batch's `stamp`**, a fingerprint of what was on
  the screen. If it changed meanwhile, the approval is refused and the batch shown
  again: nobody approves what they have not seen.
- **H10** — **An evaluation under the minimum weights** ends at verification;
  where there was no verification, or it was published before, المدير العام closes
  it with the batch. HR's manager alone never takes back a published result.
- **H11** — **«اطّلعت» belongs to a version**: a republished result is
  acknowledged again. A leaver's result is approved, stored and counted; nothing
  is sent, and no plan opens.
- **H12** — **An improvement plan has no stored manager:** it is the employee's
  manager today. Any manager who may assign the person a task may add one.
  Reminded weekly while it is empty.
- **H13** — **A result that rises to 50 or more, or is withdrawn,** cancels an
  open plan. One that falls under 50 again opens the same plan with a new end.
- **H14** — **One decision is enough on a review request** also when HR's manager
  submitted the manager's part: nobody confirms a decision on their own scores.
  And when that post is vacant.
- **H15** — **A review request may give a score** to a criterion marked «غير متاح»
  (but 03 under three tasks), and never the reverse. The result may not fall by a
  tenth.
- **H16** — **Reopening one not issued** reads the person again as on the day
  entry starts: unit, evaluator, days. If a reason still applies it is refused
  with it. **Reopening a published one** refreshes only their days; the evaluator
  stands. Refused while a review request is open.
- **H17** — **The employee's acts** are under `/api/me/evaluations`, as their
  leave and tasks are, not under `/api/performance` as §14 has the review request.
- A whole evaluation (G7) records both steps it has no one for as skipped.
- The plans are not in the audit log: one says a result was under 50. Nor are a
  task's collaborators told it belongs to one.
- A plan's end binds a task's date when it is given, not its later extensions.
- A published result closed later as not issued is marked withdrawn on its
  version. It is kept, and is read by nobody, while the evaluation is reopened
  again too.
- One not issued that had been scored keeps its job title, weights and parts when
  it is read again.
- A request decided when nobody is left to confirm it is closed that morning.

From the final review (2026-12-17):

- **Who is over a person:** never whoever took the post they were evaluated in
  (`as_manager` on the evaluation), nor anyone under them today. So with
  reading, reviewing, deciding a review, a late part, plans and notes; and a
  cycle started after a promotion asks the one above the new post.
- **The employee cannot tell that theirs is reopened.** A review asked for
  meanwhile is taken, waits, and is of the result that comes next; if none
  comes, it lapses and may be asked again. One not issued keeps its row.
- Managers off the route read the parts and the history too as they were before
  a reopening.
- What a withdrawn result was is not read from its review request either.
- A reason is sent only to move on an overdue review; with the review made
  meanwhile it is refused, never taken as the next step.

Piece 4, 2026-12-18 (`docs/superpowers/plans/2026-12-18-performance-reports.md`).

- **R1** — **Who reads reports:** المدير العام and HR's manager, everyone; a
  manager, those they are over by the rule that opens an evaluation;
  `performance.reports.view`, its scope by the unit on the evaluation (on the
  board, the unit today). Whoever reaches nobody: 403.
- **R2** — **The reader is in no row and no total**, whatever they hold: a unit's
  average beside rows one reads would give one's own result away. Two readers
  may see different totals for one unit.
- **R3** — A row is issued (a version stands, read from its snapshot), not issued
  (with the last closing's reason when reopened), or pending: counted, never
  shown.
- **R4** — A period is a year, or one of its quarters. For a year, `average` and
  the bands are of each person's annual result; the counts are of
  person-quarters.
- **R5** — A criterion's figure is its final score as the result reads it; an
  average of scores has two decimals, of results one.
- **R6** — Reports show scores, not their reasons: those stay in the evaluation.
- **R7** — The attendance and tasks reports read the figures kept with the
  result, not attendance or tasks today.
- **R8** — Top performers: band ممتاز, by the quarter's result or the annual one.
- **R9** — Unit indicators list each unit from where the reached people's units
  meet (or the unit the reader manages, if above) down to theirs: its own people
  and its subtree side by side; a dissolved unit by its name.
- **R10** — The monthly board: everyone employed any day of the month, over
  their own days, placed by today's unit (a manager by the unit they manage);
  attendance to today, tasks over the month (so `upcoming`); no score.
- **R11** — `department_id` takes the unit and its subtree; a filter only
  narrows the reach.
- **R12** — Not paginated, not exported.

From the final review (2026-12-18):

- The board reads employment as a cycle does: someone deleted, or ended with no
  last day, is not on it.
- A scope reaches a manager where they are placed (the unit they manage), not
  where they are filed.
- The annual result in a report is over the quarters the reader reaches, beside
  how many: the whole year would give away a quarter out of their reach.

Dashboard part 1, setup and HR's entry, 2026-12-18
(`../erp-dashboard/docs/superpowers/specs/2026-12-18-performance-dashboard-setup-design.md`;
piece 5 is split in three: setup and HR's entry; entry and the route; reports
and the monthly board).

- **D1** — HR's grid saves each row itself when it is left (the owner's choice);
  a save sends only the criteria changed, and an edit typed while it saves is
  saved after.
- **D2** — A new warning must take a type (F1); an old unclassified one may be
  edited without one, and shows «(غير مصنّف)» in the list with the words it was
  issued with.
- **D3** — The grid's cycle and إدارة filters come from
  `/performance/evaluations/filters`, never from the cycles list: a scorer needs
  no cycle permission and sees no unit they have nothing in.
- **D4** — The grid's rows carry no evidence; «الأدلة» reads the part on a click.
  «مرفوع» says who submitted (`submitted_by` on the list rows).
- **D5** — Readiness shows only while the cycle is open. All six permissions are
  grantable from the roles screen now, the two of parts 2–3 included.

Dashboard part 2a, entry, 2026-12-18
(`../erp-dashboard/docs/superpowers/specs/2026-12-18-performance-dashboard-route-design.md`).

- **E1** — The manager's entry page saves on «حفظ المسودة» (the owner's choice);
  leaving with changes asks first; «رفع التقييم» saves first and asks to confirm.
  What is typed and not saved is kept in that browser tab, for that account, and
  offered back on return: Back and the header's notifications leave without
  asking. Nothing is sent until «حفظ المسودة».
- **E2** — A refused submit re-reads the part, since its proposals may have
  moved; a part that moved on (submitted or returned meanwhile) is redrawn as it
  is now. A criterion refused because its proposal moved is saved again even
  unchanged; only a new save clears that refusal.
- **E3** — «انتقل إليّ» shows when the page is opened from the list; the part
  does not say who its evaluator is.
- **E4** — Notes pick their person from the manager's people today,
  **with or without an account** (`GET /performance/notes/people`; the tasks
  screens' list needs one, and a guard may have none); someone managed earlier
  in the quarter is reached from their entry page.
  A note written from the entry page is dated within the evaluated person's days
  in that quarter, its last day by default: entry starts after the quarter ends.
- **E5** — A returned HR part opens HR's grid on its cycle and person.
- **E6** — The filters answer serves «عليّ إدخالها» (`view=to_enter`) too.

Dashboard part 2b, the route, 2026-12-27 (the same design; plan
`../erp-dashboard/docs/superpowers/plans/2026-12-27-performance-dashboard-route.md`).

- **R1** — A reviewer who passes or returns an evaluation may no longer open it.
  When the page's re-read is refused after an act that worked, it goes back to
  where it was opened from, never to an error.
- **R2** — The daily digest opens «الدفعات» for المدير العام and «بانتظار
  قراري» for everyone else; each page links المدير العام to the other. The
  abilities answer says who that is (`is_general_manager`, §20.18), for the menu
  only: the server still decides.
- **R3** — `performance.review_decided` is the same for the employee and their
  evaluator. It opens the evaluation; one's own leads to «تقييماتي».
- **R4** — A plan's tasks say `can_open`: HR's manager reads a plan and may not
  open its tasks.
- **R5** — 03 marked «غير متاح» takes no score in a review decision: the tasks
  are too few for one, and the server refuses it.
- **R6** — «بانتظار قراري» and «تقييمات وحدتي» keep their filters in the
  address, and offer only cycles and units that hold a row of that list.
- **R7** — A request sent back opens with the earlier decision filled in.

Dashboard part 3, the reports and the monthly board, 2026-12-28 (design
`../erp-dashboard/docs/superpowers/specs/2026-12-28-performance-dashboard-reports-design.md`,
approved by the owner that day; plan
`../erp-dashboard/docs/superpowers/plans/2026-12-28-performance-dashboard-reports.md`).

- **B1** — Each reader chooses only among the quarters, units and people they
  reach: two answers on the server, by the reports' own reach, rather than
  `departments.view` for every manager. A manager who reaches nobody yet gets
  empty lists, not a refusal.
- **B2** — The reports open on the newest quarter with something closed.
- **B3** — A report's numbers show only under the filters they were asked with.
- **B4** — With a unit chosen, `units` still lists the units above it and
  `company` its إدارة, holding that unit's numbers; for a section's reader,
  `company` lists the إدارة above it likewise. The dashboard shows none of them:
  a row is a unit's own numbers, or it is not shown.
- **B5** — A person's page always shows the whole year, and «عبر الفترات» up to
  five years ending at it.
- **B6** — The board's names are not links, and it opens no month outside 2026
  to this year.
- **B7** — The searches on these screens read أ إ آ, ة and ى as HR's import does:
  a name is found however it was typed.
