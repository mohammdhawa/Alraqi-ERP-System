# Performance entry (piece 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Once a cycle has started, each manager enters the manager's part of their people's evaluations and HR enters its own, with the attendance and task scores proposed by the system. A late manager's part may be entered by a manager above. When both parts are in, the result and its band are stored. Managers write dated notes as evidence. Nothing is reviewed, returned, approved or shown to the employee yet (piece 3).

**Architecture:**
- **Pure rules, no database:** `AttendanceScore` and `TaskScore` turn figures into a proposed score; `EvaluationResult` turns scores and weights into a result and band.
- **Figures come from the modules that own them:** `QuarterDays` (over `AttendanceDays`) and `TaskPerformance`. `ProposedScores` is the one place that asks both.
- **Who may enter what is one service, `EntryPeople`**, used by the reads, the writes, the lists, readiness and the notifications.
- **`EntryService` is the only writer of scores**, each act in one transaction under a lock on the evaluation's row.

**Tech Stack:** Laravel 12, PHP 8.3, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-16-performance-evaluation-design.md`. This piece covers §8, §9.1–§9.3, step 1 of §9.4, the first two points of §9.5, §11.1, the first three rows of §11.8, and the matching rows of §12 and §14. The spec wins over this plan, **except** decisions G1–G15 below; Task 9 writes those into its §17.

**Branch:** `performance-entry`, cut from `performance-foundation` (`33f8be4`).

## Global Constraints

- **Files** in `app/Modules/Performance`; routes under `/api/performance` with `auth:sanctum` and `audit`; migrations in `database/migrations/Performance/`, dated `2026_12_19_…`.
- **Dates are company dates**: `AttendanceCalendar::today()`; stored dates compared with `whereDate`.
- **No second tree walk**: `ManagementChain`, `UnitManagers`, `Department::subtreeIds()`, `AccessScope`.
- **Position, not permission, for the manager's part.** HR's part needs `performance.evaluations.score` «إدخال تقييم الموارد البشرية», within the grant's scope (added to `PermissionReach::ROW_SCOPED`).
- **No score, reason or note body reaches the audit log**: the models holding them do not use `HasAuditLog`. (The request log stores no bodies, so the redaction in spec §10 needs nothing more.)
- **Refusals** are Arabic `PerformanceException`s, 422 for the wrong state and 403 for the wrong person; field errors are `ValidationException`s. Copy every message here exactly.
- **Whole-number arithmetic** for every comparison and for rounding; no float decides a score.
- **Migrations must run on MySQL too**; index names under 64 characters.
- **Never touch the owner's database**, never `migrate:fresh`, never two test runs at once.
- **No commits.** The owner commits (standing rule). Each task ends with its tests passing, Pint clean, nothing staged.
- **After each task run `tests/Feature/Auth` too.** Piece 1 found only at the end that new morph aliases and permissions must be classified in `AuditTargetStub`, `AuditLogDetailResource` and `PermissionReachTest`.

## Decisions this plan takes that the spec leaves open

| # | Decision | Task |
|---|---|---|
| G1 | **When both parts are in, the evaluation stays in `Entry`** with its result stored; piece 3 adds the step that moves it on. Until then nobody is shown the result | 5 |
| G2 | **An excused or leave day the person came to anyway** counts neither late, early nor a missing check-out, as attendance's own `shortMinutes` | 1 |
| G3 | **A duty with no check-out counts in the quarter its check-in belongs to**, not again in the next when a guard's three days cross the two. Its late arrival is not known to attendance, so it is not counted | 1 |
| G4 | **"Cannot record attendance" (§8.1)** means no active account now **and** no accepted check-in in the period. A leaver's account is closed, but their recorded days still give a proposal | 1 |
| G5 | **Tasks are read over the days the person was employed** in the quarter: a task due after they left is not held against them | 1 |
| G6 | **A criterion weighing 0** is asked of nobody. A part left with no criterion is not asked for, and entry is complete without it | 2 |
| G7 | **HR's manager's own evaluation has one part**: the manager's, with all eight criteria and one score for 02. Marked on the row when entry starts (`whole`), so a change of post later does not reshape it | 2 |
| G8 | **A proposed score is confirmed by sending it.** Nothing is filled in silently. If the figures moved meanwhile, the sent score no longer equals the proposal, and submission asks for a reason or the new score | 5 |
| G9 | **03 under three counted tasks** is stored «غير متاح» by the system whatever the draft held. «غير متاح» is open, with a reason, to every other criterion | 5 |
| G10 | **One draft per part**, shared by whoever may enter it; the last save stands. A submitted part is closed until piece 3 can return it | 4, 5 |
| G11 | **Who may enter a late manager's part:** whoever manages a unit whose subtree holds the evaluation's unit, **above the evaluator**: not someone whose own unit is at or below the one the evaluator manages. If the evaluator manages none now, any manager over the evaluation's unit. Never the employee. An extension that moves the deadline past today closes it again | 3 |
| G12 | **Nobody enters both parts of one evaluation** (except G7's). The system administrator's bypass enters nothing: a scorer needs an ordinary account with the permission | 3 |
| G13 | **Readiness also lists `without_scorer`**: people whose HR part nobody may enter, such as the only scorer | 3 |
| G14 | **A note belongs to the quarter of its date**: this quarter or the one before, until that quarter's manager's part is submitted | 7 |
| G15 | **Dated notifications go on the person's first working day** in their window, worked out from the dates with nothing stored, as the tasks' reminders. HR's daily one gets its own type, `performance.hr_entry_late` | 8 |

**Left to piece 3:** the review, verification and approval steps and their notifications; returning a part; `GET /evaluations/{id}` in full and `performance.evaluations.view`; the home card in `/api/me/summary`.

## Review Focus

- **Figures move between opening the screen and submitting** (HR corrects a check-out): the manager or HR is told, and no stale score is stored as a confirmed proposal. Task 5: `test_a_proposal_that_moved_must_be_seen_again`.
- **The direct manager and the manager above submit the same part together**, or one presses twice: one submission, the second refused. Task 5: `test_a_part_is_submitted_once`.
- **Someone asks for their own evaluation**, as manager, scorer or HR's manager, by every route: refused, and absent from their lists. Task 4: `test_nobody_reaches_their_own_evaluation`; Task 6: `test_lists_never_hold_the_caller`.
- **A leaver, a guard and someone hired mid-quarter** are each scored only on their own days. Task 1: `test_only_their_own_days_count`.
- **A manager reads HR's score of 02 before giving theirs**: never, in any response. Task 4: `test_each_part_hides_the_other`.

---

### Task 1: The two proposed scores

**Files:**
- Create: `Support/AttendanceFigures.php`, `Support/AttendanceScore.php`, `Support/TaskScore.php`, `Support/Proposal.php`, `Services/ProposedScores.php`
- Modify: `Services/QuarterDays.php`, `Models/PerformanceCycle.php` (`ruleVersion(): BelongsTo`)
- Test: `tests/Unit/Performance/ProposedScoreTest.php`, `tests/Feature/Performance/ProposedScoresTest.php`

**Interfaces:**
- Consumes: `PerformanceRules` (`absences`, `lateness`, `tasks`, keyed 5 → 2), `TaskPerformance::summarise(array $ids, $from, $to)`, `PerformanceEvaluation::employed_from/employed_to`.
- Produces:
  - `AttendanceFigures` (readonly): `int $absences, int $late, int $early, int $missingCheckouts, bool $canRecord, array $days`, where `days` is a list of `{date, kind: 'absent'|'late'|'early'|'missing_checkout', minutes: ?int}`; `toArray(): array`; `lateOrEarly(): int` = late + early + missingCheckouts.
  - `AttendanceScore::of(AttendanceFigures, PerformanceRules): ?int`, null when `canRecord` is false.
  - `TaskScore::of(int $onTime, int $late, int $counted, PerformanceRules): int`.
  - `Proposal` (readonly): `?int $score, array $figures, bool $applicable`.
  - `QuarterDays::attendanceOf(Collection<int, PerformanceEvaluation> $evaluations): array<int, AttendanceFigures>` by evaluation id, chunked by 50 as `for()`; both build their days through one private reader.
  - `ProposedScores::attendance(Collection $evaluations): array<int, Proposal>` and `::tasks(Collection $evaluations): array<int, Proposal>`, by evaluation id, with the rules the cycle was started with. `tasks()` groups evaluations by their period, so a page costs one read per distinct period.

- [ ] **Step 1: Write the failing unit test.**

```php
#[DataProvider('attendance')]
public function test_attendance_takes_the_lower_column(int $absences, int $lateOrEarly, int $score): void;
// [0,0,5] [0,2,5] [0,3,4] [1,0,4] [1,5,4] [2,0,3] [0,9,3] [3,0,2] [4,0,2] [0,15,2] [5,0,1] [0,16,1] [1,10,2]
public function test_nothing_is_proposed_for_someone_who_cannot_record(): void;   // canRecord false → null

#[DataProvider('tasks')]
public function test_tasks_follow_the_ratio(int $onTime, int $late, int $counted, int $score): void;
// [19,0,20,5] (exactly 95%) · [14,2,16,4] (93.75%) · [17,0,20,4] · [7,0,10,3] · [5,0,10,2] · [49,0,100,1] · [0,0,3,1]
```

- [ ] **Step 2: Write the failing feature test.** `PerformanceFixtures`; evaluations come from `CycleStart`. A helper this test owns, `attend(Employee $who, array $except = [])`, writes a check-in at the shift's start and a check-out at its end for each duty of the quarter not in `$except`; read the hours from `ExpectedShifts`, so guards work too.

```php
public function test_absences_lateness_and_early_leaving_are_counted(): void;
// staff attends but: absent 01-04; late past the grace 01-05; leaves early past the grace 01-06; both on 01-07
// → absences 1, late 2, early 2, proposal 4; `days` names those dates with their minutes
public function test_inside_the_grace_is_neither_late_nor_early(): void;
public function test_a_refused_day_is_an_absence_and_leave_is_not(): void;   // Rejected → 1; leave, excuse, holiday, Friday → 0
public function test_a_guards_missed_duty_is_three_absences(): void;         // every other duty attended → absences 3, proposal 2
public function test_a_missing_checkout_is_one_early_departure_a_duty(): void;
// guard, one duty MissingCheckout → missingCheckouts 1, absences 0
public function test_a_duty_across_two_quarters_counts_in_the_first(): void;
// guard with cycle start 2026-12-31 (a duty 03-31 → 04-02), no check-out: Q1 counts 1, Q2 counts 0 (G3)
public function test_coming_on_an_excused_day_is_never_late(): void;         // G2
public function test_only_their_own_days_count(): void;
// hired 2027-02-06 attending from then → absences 0; last day 2027-03-10 → absences 0 after it,
// and a task of theirs due 03-20 is not counted (G5)
public function test_an_account_that_cannot_record_gives_no_proposal(): void;
// inactive account, no check-in → score null; the same account with the quarter's check-ins → a score (G4)
public function test_fewer_than_three_tasks_do_not_apply(): void;            // 2 counted → applicable false, score null; 3 → a score
public function test_a_page_costs_the_same_queries_as_one_person(): void;    // 1 and 5 evaluations of one period differ by at most 2 queries
```

- [ ] **Step 3: Run both.** `php artisan test --filter="ProposedScoreTest|ProposedScoresTest"`. Expected: FAIL, classes not found.
- [ ] **Step 4: Implement.** In whole numbers: a task threshold is met when `(2 × onTime + late) × 100 ≥ threshold × 2 × counted`. A day counts as absent in states `Absent` and `Rejected`; late and early come from `DayFacts::lateMinutes()` and `earlyDepartureMinutes()` when `span` is null; a missing check-out once per `in->id`, when `span` is null and `in->shift_date` is on or after the person's first day in the period.
- [ ] **Step 5: Run** the filter of Step 3 plus `QuarterDaysTest|CycleStartTest`. Expected: PASS, the last two unedited.
- [ ] **Step 6: Checkpoint.**

---

### Task 2: Scores, the two parts, the result

**Files:**
- Create: migrations `2026_12_19_100000_create_performance_scores_table.php`, `…_100100_add_entry_to_performance_evaluations_table.php`, `…_100200_create_performance_events_table.php`
- Create: `Enums/EvaluationPart.php`, `Enums/Band.php`, `Enums/PerformanceEventType.php`, `Models/PerformanceScore.php`, `Models/PerformanceEvent.php`, `Support/PartCriteria.php`, `Support/EvaluationResult.php`
- Modify: `Models/PerformanceEvaluation.php`, `Services/CycleStart.php`
- Test: `tests/Unit/Performance/EvaluationResultTest.php`, `tests/Feature/Performance/EvaluationPartsTest.php`

**Interfaces:**
- Produces:
  - `performance_scores`: `evaluation_id` (cascade), `criterion`, `part`, unique triple `performance_scores_unique`; `proposed` null, `score` null, `not_available` bool default false, `reason` text null, `figures` json null, `entered_by` FK employees null.
  - `performance_evaluations` gains `whole` bool default false; `manager_submitted_by`, `hr_submitted_by` (FK employees, null); `manager_submitted_at`, `hr_submitted_at`; `training_need` text null; `weights_scored` tiny null; `result` decimal(4,1) null; `band` tiny null.
  - `performance_events`: `evaluation_id` (cascade), `actor_id` FK users null, `type`, `data` json null, `created_at` only. `PerformanceEventType::PartSubmitted = 1`. `PerformanceEvaluation::record(PerformanceEventType, ?User, array $data)`.
  - `enum EvaluationPart: int { Manager = 1; Hr = 2; }`, `key()`: `manager`, `hr`; `label()`: «جزء المدير», «جزء الموارد البشرية».
  - `enum Band: int { Excellent = 1; VeryGood = 2; Good = 3; Acceptable = 4; Improvement = 5; }`, labels «ممتاز», «جيد جداً», «جيد», «مقبول», «خطة تحسين»; `static of(float $result): self` at 90, 75, 60, 50.
  - `PartCriteria::for(PerformanceEvaluation, EvaluationPart): list<Criterion>`: manager 2, 3, 4, 5, 7, 8; HR 1, 2, 6; when `whole`, manager all eight and HR none; criteria of weight 0 left out. `PartCriteria::complete(PerformanceEvaluation): bool`: every part with a criterion is submitted.
  - `EvaluationResult::of(array $weights, Collection<int, PerformanceScore> $scores): self` with `int $weightsScored, ?float $result`; result null when no weight is scored.

- [ ] **Step 1: Write the failing tests.**

```php
// EvaluationResultTest — the default weights 15/10/30/15/10/5/5/10
public function test_a_worked_example(): void;
// 01=5, 02=3 and 4, 03=4, 04=4, 05=3, 06=5, 07=4, 08 «غير متاح» → weightsScored 90, result 81.1, Band::VeryGood
public function test_all_fives_and_all_ones(): void;                  // 100.0 Excellent · 20.0 Improvement
public function test_one_side_of_conduct_not_available(): void;       // the other's score stands; both → weight 10 leaves
public function test_rounding_is_half_up(): void;                     // Σ doubled score × weight 594 over 80 → 74.25 → 74.3
public function test_nothing_scored_has_no_result(): void;            // weightsScored 0, result null
#[DataProvider('bands')] public function test_band_edges(float $result, Band $band): void;
// 90.0 Excellent · 89.9 VeryGood · 75.0 VeryGood · 74.9 Good · 60.0 Good · 59.9 Acceptable · 50.0 Acceptable · 49.9 Improvement

// EvaluationPartsTest
public function test_hr_manager_has_one_part(): void;
// started cycle: hrHead's evaluation whole=true, evaluator gm, manager part 8 criteria, HR part none; everyone else whole=false
public function test_a_later_change_of_post_does_not_reshape_it(): void;   // HR's manager becomes headPerf → hrHead's row still whole, headPerf's not
public function test_a_weightless_criterion_is_asked_of_nobody(): void;    // weights {3:100} → manager [3], HR []; complete once the manager's part is in
```

- [ ] **Step 2: Run.** `php artisan test --filter="EvaluationResultTest|EvaluationPartsTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** Each criterion's score is held doubled (02: the two added, or one side doubled). With `S = Σ doubled × weight` and `W` = the weights scored, the result in tenths is `intdiv(200 × S + W, 2 × W)`. `whole` is set in `CycleStart` from `HrSenders::hrUnit()?->manager_id`.
- [ ] **Step 4: Run** the filter plus `CycleStartTest`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 3: Who may enter

**Files:**
- Create: `Services/EntryPeople.php`
- Modify: `Services/CycleReadiness.php`, `database/seeders/PermissionSeeder.php`, `app/Modules/Auth/Support/PermissionReach.php`, `PermissionSeederTest` (56), `PermissionReachTest`
- Test: `tests/Feature/Performance/EntryPeopleTest.php`, `CycleReadinessTest`

**Interfaces:**
- Consumes: `CycleDeadlines::dueOn()`, `UnitManagers::unitOf()`, `HrSenders::hrUnit()`, `AccessScope::for()`.
- Produces:
  - `employeeOf(User): Employee`, else 403 «لا يمكنك فتح هذا التقييم.» (`EntryPeople::CANNOT_OPEN`).
  - `mayEnter(PerformanceEvaluation, EvaluationPart, User): bool` — position alone, whatever the part's state.
  - `mayRead(PerformanceEvaluation, EvaluationPart, User): bool` — `mayEnter`, or whoever submitted that part.
  - `enterable(User, EvaluationPart): Builder<PerformanceEvaluation>` — the same rule as a query, over evaluations in `Entry`.
  - `scorers(): Collection<int, User>` — active, not system administrators, linked to an employee, whose grants carry the permission.
  - `readiness.settle.without_scorer`: employee stubs.

**The rule.**
- *Manager's part:* the evaluator always; after the deadline, G11. Never the employee; never whoever submitted HR's part. As a query, G11 is: the evaluation's `department_id` is in the subtree of the caller's unit, its division's deadline has passed, and its `evaluator_id` is not the manager of the caller's unit or of any unit above it.
- *HR's part:* a scorer whose scope covers the evaluation's `department_id`, who is not the employee, the evaluator, the submitter of the manager's part, or HR's manager; never for a `whole` evaluation.

- [ ] **Step 1: Write the failing test.** Scorers are `clerk1` and `clerk2` with a company-wide grant; today is 2027-04-03 and entry is due 2027-04-13.

```php
public function test_the_evaluator_enters_and_the_managers_above_only_once_late(): void;
// staff: headA1 yes; headA and gm no on 04-13, yes on 04-14; headB never; staff never
public function test_an_extension_closes_the_take_over(): void;        // 04-14 with A extended to 04-20 → headA no, headA1 yes
public function test_a_manager_filed_in_the_board_is_evaluated_by_the_general_manager(): void;   // headB: gm yes, nobody else on 04-14
public function test_a_new_holder_of_the_post_waits_for_the_deadline(): void;
// A1 passes from headA1 to staff2 on 04-05. For staff: headA1 yes, staff2 no; on 04-14 staff2 yes.
// For headA1 (evaluator headA, still above A1): staff2 no even on 04-14, gm yes
public function test_who_enters_hrs_part(): void;
// staff: clerk1 yes, hrHead no even with the permission, headA1 no with it (the evaluator);
// clerk1's own: clerk1 no, clerk2 yes; a grant scoped to A: staff yes, headB no; hrHead's evaluation: nobody
public function test_the_administrators_bypass_enters_nothing(): void;  // super_admin linked to an employee of HRP: HR's part no
public function test_nobody_enters_both_parts(): void;                  // headA, a scorer, submitted HR's part of staff; on 04-14 the manager's part: no
public function test_the_query_and_the_rule_agree(): void;              // for every person and part, on 04-13 and 04-14: ids equal
public function test_readiness_lists_who_has_no_scorer(): void;
// only clerk1 scores → [clerk1]; with clerk2 → []; with none → everyone but hrHead
```

- [ ] **Step 2: Run.** `php artisan test --filter=EntryPeopleTest`. Expected: FAIL.
- [ ] **Step 3: Implement**, and seed the permission. `AccessScope` answers "all" for a system administrator, so refuse them before asking it.
- [ ] **Step 4: Run** the filter plus `CycleReadinessTest` and `tests/Feature/Auth`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 4: Reading and drafting a part

**Files:**
- Create: `Services/EntryService.php` (draft only here), `Services/PartPresenter.php`, `Services/CriterionEvidence.php`, `Requests/PartRequest.php`, `Controllers/PartController.php`
- Modify: `routes.php`
- Test: `tests/Feature/Performance/PartTest.php`

**Interfaces:**
- Produces:
  - `GET /evaluations/{evaluation}/parts/{part}` and `PUT` the same, `part` in `manager|hr`; no permission middleware.
  - PUT body: `{"scores": {"4": {"score": 4, "not_available": false, "reason": null}}, "training_need": "…"}`. Criteria not named keep their draft; a named one is replaced whole. `score` null or 1–5, `reason` max 1000, `training_need` max 1000 and for the manager's part only.
  - `EntryService::draft(PerformanceEvaluation, EvaluationPart, User, array $scores, ?string $trainingNeed): void`.
  - `CriterionEvidence::for(PerformanceEvaluation, EvaluationPart): array<int, array>` by criterion.
  - The response of both:

```json
{
  "id": 31, "part": "manager", "submitted": false, "submitted_at": null, "submitted_by": null,
  "cycle": { "id": 2, "label": "الربع الأول 2027" }, "due_on": "2027-04-13", "late": false, "can_enter": true,
  "employee": { "id": 5, "full_name": "…", "employee_number": "…" },
  "unit": { "id": 9, "name": "…" }, "job_title": { "id": 3, "name": "…" },
  "employed_from": "2027-01-01", "employed_to": "2027-03-31",
  "criteria": [
    { "criterion": 3, "code": "03", "label": "المهام والإنتاج", "weight": 30, "applicable": true,
      "proposed": 4, "figures": { "counted": 16, "on_time": 14, "late": 2, "not_done": 0, "pending_review": 0, "ratio": 93.75 },
      "score": null, "not_available": false, "reason": null, "evidence": [] }
  ],
  "training_need": null
}
```

**Evidence by criterion** (§5.1, §11.7): 02, the quarter's warnings of conduct types, and 08 those of safety types: `{type, issued_on, number}`, never the notes; 03, `TaskPerformance::evidence()` (tasks awaiting review first, §8.2); 04, its rows with `returns > 0`; 06, documents sent to the employee in the quarter: `{title, sent_at, status, status_label}`; 01, `figures.days`. In a `whole` part all of them.

- [ ] **Step 1: Write the failing test.**

```php
public function test_the_evaluator_reads_their_part_with_its_proposal(): void;
// headA1 for staff: criteria [2,3,4,5,7,8]; 03 proposed and figures present; a draft is empty
public function test_hr_reads_its_part(): void;                         // clerk1: criteria [1,2,6]; 01 proposed, its days listed
public function test_each_part_hides_the_other(): void;
// clerk1 drafts 02 = 2 with a reason: headA1's response holds neither the score nor the text, and the other way round
public function test_nobody_reaches_their_own_evaluation(): void;
// staff, headA1, clerk1 (a scorer), hrHead, each for their own, GET and PUT, both parts → 403 «لا يمكنك فتح هذا التقييم.»
public function test_a_draft_is_saved_unchecked_and_by_criterion(): void;
// PUT 04 = 5 with no reason → 200; PUT 05 = 3 → 04 still 5; PUT 04 {score:null} → cleared
public function test_a_draft_refuses_what_can_never_be_a_score(): void;
// 6, 0, 2.5, "4x" → 422 on scores.4.score; criterion 1 in the manager's part, or a weight-0 one → 422 «هذا المعيار ليس في هذا الجزء.»;
// a score together with not_available → 422 «اختر درجة أو «غير متاح»، لا الاثنين.»
public function test_evidence_goes_to_its_criterion(): void;
// a conduct, a safety, an attendance and an unclassified warning in the quarter, a conduct one before it:
// 02 holds one, 08 one; a task returned twice in 04; a refused document in HR's 06 «مرفوض من الموظف»
public function test_a_submitted_part_takes_no_draft(): void;           // manager_submitted_at set → 422 «رُفع هذا الجزء، فلا يُعدَّل.»
public function test_an_evaluation_not_in_entry_is_closed(): void;      // not issued → 422 «هذا التقييم ليس في مرحلة الإدخال.»
```

- [ ] **Step 2: Run.** `php artisan test --filter=PartTest`. Expected: FAIL, 404.
- [ ] **Step 3: Implement.** Once a part is submitted, the presenter shows its **stored** proposals and figures, and computes none. Message of PUT: «تم حفظ المسودة.».
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 5: Submitting

**Files:**
- Create: `Support/ScoreCheck.php`, `Requests/SubmitHrPartsRequest.php`
- Modify: `Services/EntryService.php`, `Controllers/PartController.php`, `routes.php`
- Test: `tests/Unit/Performance/ScoreCheckTest.php`, `tests/Feature/Performance/PartSubmitTest.php`

**Interfaces:**
- Produces:
  - `POST /evaluations/{evaluation}/parts/{part}/submit` → the part as in Task 4, «تم رفع التقييم.».
  - `POST /evaluations/submit-hr {evaluation_ids: int[]}` (1–50, distinct) → `{submitted: int[], refused: [{id, errors: {field: [message]}}]}`, each evaluation in its own transaction, so one refused row stops no other. Message «رُفع N من M.». An id the caller may not enter is refused with `CANNOT_OPEN`, under the field `evaluation`.
  - `ScoreCheck::violation(Criterion, ?PerformanceScore $draft, ?Proposal): ?string`.
  - `EntryService::submit(PerformanceEvaluation, EvaluationPart, User): PerformanceEvaluation`.

**`ScoreCheck`, in order** (03 under three tasks never reaches it, G9):

| Case | Message, on `scores.{criterion}` |
|---|---|
| Neither a score nor «غير متاح» | «أدخل درجة هذا المعيار أو اختر «غير متاح».» |
| «غير متاح» on 03 | «لا يُختار «غير متاح» لمعيار المهام.» |
| «غير متاح» without a reason | «السبب مطلوب.» |
| A proposal exists and the score equals it | accepted, no reason needed |
| A proposal exists and the score differs, without a reason | «الدرجة تخالف المقترح (N)، فالسبب مطلوب.» |
| No proposal; 1, 2 or 5 without a reason | «السبب مطلوب لهذه الدرجة.» |

- [ ] **Step 1: Write the failing tests.** `ScoreCheckTest`: one case per row, and a reason of spaces only counts as none. `PartSubmitTest`:

```php
public function test_a_complete_part_is_submitted(): void;
// headA1 for staff → manager_submitted_by headA1's employee id, the time, 03's proposed and figures stored, one PartSubmitted event holding the scores
public function test_every_fault_is_named_at_once(): void;             // 04 missing, 05 = 5 with no reason → 422 with both keys; nothing stored
public function test_a_proposal_that_moved_must_be_seen_again(): void;
// 15 tasks on time and one open past its date → 03 proposed 4, drafted 4; the open one is cancelled → proposal 5
// → 422 on scores.3 naming (5); sending 5, or 4 with a reason → accepted
public function test_under_three_tasks_is_not_available_by_itself(): void;   // a drafted 4 on 03 → stored not_available, score null, figures counted 2
public function test_both_parts_in_store_the_result(): void;
// Task 2's worked example entered by headA1 and clerk1 → result 81.1, band 2, weights_scored 90, status still Entry; after the first part alone, null
public function test_under_the_minimum_stores_no_result(): void;
// 03, 08 and 07 «غير متاح» → weights_scored 55, result and band null; 03 and 08 alone → 60 and a result
public function test_the_general_manager_submits_hr_managers_whole_part(): void;   // gm for hrHead: eight criteria, one score of 02 → complete, result stored
public function test_a_part_is_submitted_once(): void;
// on 04-14 headA submits staff's part, then headA1 → 422 «رُفع هذا الجزء، فلا يُعدَّل.»; one event; submitted_by headA
public function test_hr_submits_a_page_at_once(): void;
// staff and staff2 complete, headA with no 06, clerk1's own → submitted 2, refused 2 with their errors
public function test_a_stored_score_does_not_move(): void;
// after submission: a check-out corrected, a task cancelled, a rule version for the next quarter → the part reads the same
```

- [ ] **Step 2: Run.** `php artisan test --filter="ScoreCheckTest|PartSubmitTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** Order inside the transaction: lock the evaluation's row; `mayEnter`; status; part not submitted; proposals; `ScoreCheck` over `PartCriteria`; store; when `PartCriteria::complete`, the result against the cycle's `minWeightShare`; the event.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 6: The lists, and progress by part

**Files:**
- Create: `Services/EvaluationLists.php`, `Requests/EvaluationsIndexRequest.php`, `Resources/EntryRowResource.php`, `Controllers/EvaluationController.php`
- Modify: `routes.php`, `Services/CycleProgress.php`
- Test: `tests/Feature/Performance/EvaluationListTest.php`, `CycleStartTest` (progress)

**Interfaces:**
- Produces:
  - `GET /evaluations?view=to_enter|hr_entry&state=open|submitted&cycle_id=&division_id=&search=&page=&per_page=` (default `open`, 25 a page, at most 50). `search` matches name or number as the employees list does (`SearchTerm`).
  - `to_enter` row: `{id, cycle, employee, unit, job_title, due_on, late, passed_up, has_draft, submitted_at}`; `passed_up` is true when the caller is not the evaluator. `state=submitted`: those the caller submitted.
  - `hr_entry` row: the same, without `passed_up`, plus `scores`: criteria 1, 2 and 6 as in Task 4 without `evidence`, 01 with its `proposed` and figures without `days`. `state=submitted`: every submitted one `mayRead` allows.
  - `progress` and each of its `divisions` gain `parts: {manager: {submitted, total}, hr: {submitted, total}}`, counted over evaluations in `Entry`, a part nobody is asked for left out.

- [ ] **Step 1: Write the failing test.**

```php
public function test_a_manager_sees_their_own_people(): void;        // headA1 → [staff, staff2]; headB → []; gm → [headA, headB, hrHead]
public function test_late_ones_pass_up_the_tree(): void;             // 04-14: headA → headA1 (own), staff and staff2 with passed_up true
public function test_hrs_grid_holds_proposals_and_drafts(): void;    // clerk1: everyone but clerk1 and hrHead (7), 01 proposed on each
public function test_hrs_manager_has_an_empty_grid(): void;
public function test_lists_never_hold_the_caller(): void;            // every fixture person, both views, on 04-03 and 04-14
public function test_submitted_parts_move_to_the_other_state(): void;
public function test_filters_and_totals_agree(): void;               // division_id, search by number, per_page 2 → meta.total right
public function test_the_grid_costs_a_fixed_number_of_queries(): void;   // 3 rows and 7 rows differ by at most 3
public function test_progress_counts_parts(): void;                  // after one manager's part in A: A's manager {1, 4}; never a name
```

- [ ] **Step 2: Run.** `php artisan test --filter="EvaluationListTest|CycleStartTest"`. Expected: FAIL.
- [ ] **Step 3: Implement** over `EntryPeople::enterable()`. The grid's proposals are read for the page's unsubmitted rows only.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 7: Notes

**Files:**
- Create: migration `2026_12_19_110000_create_performance_notes_table.php`; `Models/PerformanceNote.php`, `Services/PerformanceNotes.php`, `Requests/NoteRequest.php`, `Requests/NotesIndexRequest.php`, `Resources/NoteResource.php`, `Controllers/NoteController.php`
- Modify: `routes.php`, `PartPresenter.php`, `AppServiceProvider.php` (alias `performance_note`), `AuditTargetStub.php` («ملاحظة أداء»), `AuditLogDetailResource.php` (`auth.audit.view`; no row of it exists)
- Test: `tests/Feature/Performance/NoteTest.php`

**Interfaces:**
- Produces:
  - `performance_notes`: `employee_id`, `author_id` (employees), `body` text, `noted_on` date, `created_at` only; index `(employee_id, noted_on)`. No `HasAuditLog`, no update or delete route.
  - `POST /notes {employee_id, body (max 2000), noted_on, attachments[]}` (`TaskAttachmentRules`) → 201 «تم حفظ الملاحظة.»; `GET /notes?employee_id=&year=&quarter=`, newest first; `GET /notes/{note}/attachments/{attachment}`.
  - Row: `{id, employee, author, body, noted_on, created_at, attachments: [{id, name, mime_type, size}]}`.
  - `PerformanceNotes::unitsIn(Employee, Quarter): list<int>` — the units of the postings overlapping the quarter; the unit they manage; their present unit as well when the quarter is the current one, or when no posting names a unit.
  - The manager's part gains `notes`: that quarter's, all authors'. HR's part does not.

**Who writes:** whoever manages a unit (`UnitManagers::unitOf`) whose subtree holds one of `unitsIn()`; never the employee. **Who reads:** whoever manages the employee's present unit that way, everything; any other author, their own; whoever may read the manager's part, that quarter's, there. The employee, never.

- [ ] **Step 1: Write the failing test.**

```php
public function test_any_manager_above_writes(): void;               // headA1, headA and gm about staff → 201; headB, staff2 and staff → 403 «لا يمكنك كتابة ملاحظة عن هذا الموظف.»
public function test_a_former_manager_may_still_speak(): void;       // staff moved from A1 to B on 2027-03-01: headA1 about 02-10 → 201; about 04-02 → 403; headB about 03-05 → 201
public function test_the_general_manager_notes_a_manager_filed_in_the_board(): void;   // gm about headB → 201
public function test_a_note_belongs_to_an_open_quarter(): void;
// tomorrow → 422 «لا تُكتب ملاحظة بتاريخ لم يأتِ.»; 2026-12-31 → 422 «لا تُكتب ملاحظة إلا عن هذا الربع أو الذي قبله.»;
// 03-20 before any cycle → 201; after the manager's part of Q1 is submitted → 422 «رُفع تقييم هذا الربع، فلا تُضاف إليه ملاحظات.», about 04-02 → 201
public function test_notes_are_evidence_in_the_managers_part_only(): void;   // headA1's part lists headA's note; clerk1's HR part has no `notes` key
public function test_the_employee_never_reads_a_note(): void;        // staff, and headA1 about themself: list 403, file 403
public function test_an_author_who_moved_reads_only_their_own(): void;
public function test_a_file_goes_with_its_note(): void;              // stored and streamed; another note's attachment id → 404; a failed save leaves no file
```

- [ ] **Step 2: Run.** `php artisan test --filter=NoteTest`. Expected: FAIL.
- [ ] **Step 3: Implement**, storing files as `TaskComments::post()` does.
- [ ] **Step 4: Run** the test plus `PartTest` and `tests/Feature/Auth`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 8: Notifications

**Files:**
- Create: `Services/PerformanceNotifier.php`, `Services/EntryReminders.php`, `app/Console/Commands/SendPerformanceReminders.php` (`performance:daily`)
- Modify: `NotificationEventCatalogue.php`, `CycleController::start`, `routes/console.php` (08:00 company time, after the tasks' reminders)
- Test: `tests/Feature/Performance/EntryNotificationTest.php`, `tests/Feature/Shared/NotificationEventCatalogueTest.php`

**Interfaces:**
- Consumes: `EntryPeople::enterable()` and `scorers()`, `TaskCalendar::nextWorkingDay($employeeId, $after)` and `workingOn()`, `ManagementChain::resolve()`.
- Produces — each one message a person with a count, its reference the cycle:

| Type and label | To | Day | Body |
|---|---|---|---|
| `performance.entry_started` «بدأ إدخال التقييم» | evaluators; scorers | the start, after its commit | «عدد التقييمات بانتظار إدخالك: N. المهلة: Y-m-d.» |
| `performance.entry_due_soon` «اقتربت مهلة التقييم» | evaluators and scorers with parts missing | `nextWorkingDay(them, due − 3) == today`, and today ≤ due | the same |
| `performance.entry_passed_up` «انتقل إليك إدخال تقييمات» | the next manager up | `nextWorkingDay(them, due) == today` | «عدد التقييمات التي تأخر مديرها المباشر: N.» |
| `performance.hr_entry_late` «تقييمات الموارد البشرية متأخرة» | HR's manager | every working day while any is late | «عدد التقييمات التي تنتظر جزء الموارد البشرية: N.» |

**The next manager up**, matching G11: the one `ManagementChain` gives above the unit the evaluator manages, when that unit is over the evaluation's; otherwise the one it gives for the evaluation's unit (the root standing in for مجلس الإدارة). Never the employee; nobody above المدير العام. Where divisions have different deadlines, each is judged by its own, and the body names the earliest.

- [ ] **Step 1: Write the failing test.**

```php
public function test_the_start_tells_each_once_with_a_count(): void;
// headA1 gets one (2), gm one (3), clerk1 one (7: everyone but themself and hrHead); staff none; a refused second start sends nothing
public function test_two_days_before(): void;                        // 04-11: those with parts missing, once; 04-10 and 04-12 none; headA1 with all submitted none
public function test_a_late_part_is_passed_up_once(): void;          // 04-14: headA one (2: staff, staff2); gm one (2: headA1, headPerf); 04-15 none
public function test_a_day_off_moves_it_to_the_next_working_day(): void;   // A extended to 04-15: Friday 04-16 none, Saturday 04-17 headA
public function test_a_vacated_post_passes_to_its_new_holder(): void;      // A1 given to staff2 on 04-05: on 04-14 staff2 is told of staff, headA of staff2
public function test_the_general_managers_late_parts_go_nowhere(): void;
public function test_hrs_manager_hears_daily_while_hr_is_late(): void;     // 04-14 and 04-15 one each; none once all are in
public function test_the_command_is_scheduled_at_eight(): void;
```

- [ ] **Step 2: Run.** `php artisan test --filter=EntryNotificationTest`. Expected: FAIL.
- [ ] **Step 3: Implement** as `TaskNotifier` and `TaskReminders` do.
- [ ] **Step 4: Run.** `php artisan test --filter="EntryNotificationTest|NotificationEventCatalogueTest|NotificationTest"`, then `tests/Feature/Auth`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 9: Documents, the walk, the whole suite

- [ ] **Step 1: API document.** The permission table (§2), the quick reference (§10), the notification types where the tasks' are listed, and new §23.6 (who enters what), §23.7 (a part: read, draft, submit, HR's page), §23.8 (the lists), §23.9 (notes); §23.1 and §23.2 for the new keys.
- [ ] **Step 2: Postman.** Folders «Performance - entry» and «Performance - notes», every new route, checked against `route:list`; variables `evaluationId`, `noteId`.
- [ ] **Step 3: Spec.** G1–G15 in §17, dated; §9.5, §11.1 and §11.8 corrected where they say otherwise; §12's `performance_evaluations` and `performance_scores` rows.
- [ ] **Step 4: `START_HERE.md`.** Built; deploy: `migrate`, `PermissionSeeder`, give `performance.evaluations.score` to at least two people who are neither HR's manager nor a system administrator; next, piece 3.
- [ ] **Step 5: `docs/manual-test-scenarios/performance-entry.md`** in Arabic, walked over HTTP on a throwaway SQLite file outside the repository, with a finished quarter and the real clock (**not** `dev:clock`, which moves the owner's running server too): a manager's part with a moved proposal, HR's page with one refused row, a late take-over, a note with a file, each person refused their own.
- [ ] **Step 6: MySQL grammar.** Compile every new migration with MySQL's grammar, without a connection. Expected: all compile; no index name over 64 characters.
- [ ] **Step 7: The whole suite.** `php artisan test`, then `vendor/bin/pint --test`. Expected: no failure. **Read the summary line**, not the exit of a pipe.
- [ ] **Step 8: `git status`.** Only this plan's files and the owner's PDF; nothing staged.

Then one fresh reviewer over the branch, with the Review Focus above.
