# Performance route (piece 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An evaluation whose parts are in goes through review, HR's verification and المدير العام's approval by the batch, and is published to the employee. Any of the three may return it. Afterwards the employee may acknowledge it and ask once for a review, HR's manager may reopen it, and a result under 50 opens an improvement plan.

**Architecture:**
- **`EvaluationSteps` says who holds each step**, read from the tree every time, never stored. Lists, decisions, the daily message and the home card all ask it.
- **`EvaluationRoute` is the only writer of an evaluation's status.** Its `settle()` skips every step nobody should take; submission, each decision and the daily command all call it, so a post that changes hands strands nothing.
- **`Publication` is the only way to a published result**, from a batch or from a review request. It stores a version, and everyone who is not on the route reads the last version, never the work in progress.
- **`EvaluationReaders` says who opens an evaluation**, and whether they see the work or only the version.

**Tech Stack:** Laravel 12, PHP 8.3, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-16-performance-evaluation-design.md`. This piece covers §9.4 from step 2, the rest of §9.5, §9.6, §10, §11.2–§11.4, §11.6, the rest of §11.8, and the matching rows of §12 and §14. The spec wins over this plan, **except** decisions H1–H17 below; Task 10 writes those into its §17.

**Branch:** `performance-route`, cut from `performance-entry` (`075eec3`).

## Global Constraints

- **Files** in `app/Modules/Performance`; routes under `/api/performance`, and the employee's own under `/api/me`; `auth:sanctum` and `audit`; migrations in `database/migrations/Performance/`, dated `2026_12_20_…`.
- **Every act** runs in one transaction that first locks the evaluation's row (a batch: its rows, by id), then checks the person, then the state. The cycle's row is locked after, never before. Notifications follow the commit.
- **Position, not permission,** for review, verification, approval, review requests, reopening and plans. The system administrator's bypass opens screens, not steps.
- **Nobody reads or decides their own evaluation**, whatever they hold, by any route but `/api/me`.
- **The employee is never sent** a score, a reason, a note, a proposal or who decided. The push does not carry the result.
- **No score or reason reaches the audit log**: the models holding them do not use `HasAuditLog`.
- **Posts are read as `EntryPeople` reads them**: `UnitManagers::unitOf()`, so an inactive unit is no step and the board never is. `EvaluationSteps` holds the one climb; no second one.
- **Dates are company dates**; stored dates compared with `whereDate`. Day counts are calendar days.
- **Refusals** are Arabic `PerformanceException`s, 422 for the wrong state and 403 for the wrong person; field errors are `ValidationException`s. Copy every message here exactly.
- **Migrations must run on MySQL too**; index names under 64 characters.
- **Never touch the owner's database**, never `migrate:fresh`, never two test runs at once.
- **No commits.** The owner commits (standing rule). Each task ends with its tests passing, Pint clean, nothing staged.
- **After each task run `tests/Feature/Auth` too**: new morph aliases, permissions and notification types are classified there.

## Decisions this plan takes that the spec leaves open

| # | Decision | Task |
|---|---|---|
| H1 | **Who reviews:** the first manager up the tree above the one who submitted the manager's part; if that person manages none of those units now, the first manager over the employee. Never the employee, nor whoever submitted either part. A post whose holder has no active account is climbed past. If it lands on المدير العام, HR's manager or nobody, there is no review step | 1 |
| H2 | **A post that changes while an evaluation waits:** the new holder has it at once. If the step no longer applies, the evaluation moves on that morning (`performance:daily`). An evaluation of someone who has since become المدير العام is closed «لا مدير له في الهيكل» | 1 |
| H3 | **HR's manager post vacant** means nobody on it. A closed account is not a vacancy: verification waits, since skipping it silently would be worse | 1 |
| H4 | **Returning** takes the submission off the named part and keeps its scores as the draft. It may be submitted again by the one who submitted it (for HR's part, only while they still hold the permission) or whoever may enter it now. Its own deadline is today + the entry days, if later than the division's | 2 |
| H5 | **The overdue review** (§9.5): from the day after its days end, HR's manager may pass it on with a reason; the reviewer still can until someone does | 2 |
| H6 | **HR's manager sees every evaluation by position**, without `performance.evaluations.view`: they verify and reopen all of them | 3 |
| H7 | **While an evaluation is in entry,** anyone who may come to enter a part — its evaluator, a manager over the person (المدير العام included), one of HR's scorers — sees which parts are in, and no scores outside their own part, even with the view permission. Drafts are shown to nobody else | 3 |
| H8 | **A batch is ready** when none of its evaluations is before approval, leaving aside those المدير العام returned and those reopened: these are *supplementary*, and are approved as they arrive | 4 |
| H9 | **Approving sends the batch's `stamp`**, a fingerprint of what was on the screen. If it changed meanwhile, the approval is refused and the batch shown again: nobody approves what they have not seen | 4 |
| H10 | **An evaluation under the minimum weights** ends at verification; where there was no verification, or it was published before, المدير العام closes it with the batch. HR's manager alone never takes back a published result | 2, 4 |
| H11 | **«اطّلعت» belongs to a version**: a republished result is acknowledged again. A leaver's result is approved, stored and counted; nothing is sent, and no plan opens | 4, 6 |
| H12 | **An improvement plan has no stored manager:** it is the employee's manager today. Any manager who may assign the person a task may add one. Reminded weekly while it is empty | 5 |
| H13 | **A result that rises to 50 or more, or is withdrawn,** cancels an open plan. One that falls under 50 again opens the same plan with a new end | 5 |
| H14 | **One decision is enough on a review request** also when HR's manager submitted the manager's part: nobody confirms a decision on their own scores. And when that post is vacant | 7 |
| H15 | **A review request may give a score** to a criterion marked «غير متاح» (but 03 under three tasks), and never the reverse. The result may not fall by a tenth | 7 |
| H16 | **Reopening one not issued** reads the person again as on the day entry starts: unit, evaluator, days. If a reason still applies it is refused with it. **Reopening a published one** refreshes only their days; the evaluator stands. Refused while a review request is open | 8 |
| H17 | **The employee's acts** are under `/api/me/evaluations`, as their leave and tasks are, not under `/api/performance` as §14 has the review request | 6, 7 |

**Left to piece 4:** every report, the annual result, the monthly board. **Left to pieces 5 and 6:** screens.

## Review Focus

- **Two people decide at once, or one presses twice** (reviewer and HR's manager on an overdue review; المدير العام on a batch): one event, one version, the second refused. Task 2: `test_a_step_is_taken_once`; Task 4: `test_a_batch_is_approved_once`.
- **A batch changes between opening it and approving it**: refused by the stamp, nothing published. Task 4: `test_a_batch_that_changed_must_be_seen_again`.
- **Someone reaches their own evaluation** as reviewer, HR's manager, المدير العام's scope or view permission, by every route here: refused, and absent from lists, counts and batches. Task 3: `test_nobody_opens_their_own`.
- **A manager or the employee opens an evaluation being reopened**: they see the last approved version, never the work. Task 8: `test_everyone_else_reads_the_last_version`.
- **A post falls vacant, or changes hands, with evaluations waiting on it**: none is stranded and none is skipped past a holder who exists. Task 1: `test_a_changed_post_strands_nothing`.

---

### Task 1: Who holds each step, and moving on

**Files:**
- Create: `Services/EvaluationSteps.php`, `Services/EvaluationRoute.php`, `database/migrations/Performance/2026_12_20_100000_add_route_to_performance_evaluations_table.php`
- Modify: `Services/EntryService.php`, `Models/PerformanceEvaluation.php`, `Enums/PerformanceEventType.php`, `Enums/EvaluationStatus.php` (`isOver(): bool` for Published and NotIssued)
- Test: `tests/Feature/Performance/Concerns/RouteFixtures.php`, `tests/Feature/Performance/EvaluationStepsTest.php`; `PartSubmitTest` (the status after both parts)

**Interfaces:**
- Migration: `entry_due_on` date null; `supplementary` boolean default false.
- Produces:
  - `PerformanceEventType`: `PartSubmitted 1, Reviewed 2, ReviewPassedOn 3, Verified 4, StepSkipped 5, Returned 6, Approved 7, NotIssued 8, Acknowledged 9, ReviewRequested 10, ReviewDecided 11, ReviewSentBack 12, ReviewConfirmed 13, Reopened 14`, each with an Arabic label.
  - `EvaluationSteps::managerAbove(Collection<int, PerformanceEvaluation>): array<int, ?int>` — evaluation id → employee id, H1's climb **before** its last sentence. Units and managers are read once per call, whatever the count.
  - `EvaluationSteps::holders(Collection): array<int, ?int>` — who the present status waits on: Review → `managerAbove`; Verification → HR's manager; Approval → المدير العام; else null.
  - `EvaluationSteps::hrManagerId(): ?int` (null when the post is empty or its holder deleted), `::generalManagerId(): ?int`.
  - `EvaluationRoute::settle(PerformanceEvaluation $locked): void` and `::settleAll(): int` (one transaction each, over evaluations not over).
  - `RouteFixtures` (uses `EntryFixtures`): `complete(string $person, int $score = 4, array $notAvailable = []): PerformanceEvaluation` submits every asked part through `EntryService` with the fixture's evaluator and clerk1 (clerk2 for clerk1), a reason on each score; `statusOf(string $person): EvaluationStatus`.

**`settle()`**, repeated until nothing changes; each skip records `StepSkipped {step}`, each move sets `status_since`:

| Status | Moves to | When |
|---|---|---|
| any not over | Not issued, `NoManager` | the employee is المدير العام now |
| Entry | Approval | every part in, and `whole` |
| Entry | Review | every part in |
| Review | Verification | `managerAbove` is null, المدير العام or HR's manager |
| Verification | Approval | no HR's manager, or they are the employee |

- [ ] **Step 1: Write the failing test.**

```php
#[DataProvider('routes')]
public function test_the_first_step_after_entry(string $person, EvaluationStatus $status, ?string $holder): void;
// every row of §9.4's table:
// staff → Review, headA · headA1 (by headA) → Verification, hrHead · headA and headB (by gm) → Verification, hrHead
// clerk1 (by headPerf; above is hrHead) → Verification, hrHead · headPerf (by hrHead) → Verification, hrHead · hrHead → Approval, gm
public function test_review_follows_whoever_submitted(): void;       // 04-14, headA submits staff's part → above is gm → Verification
public function test_whoever_entered_hrs_part_is_climbed_past(): void;
// clerk1 enters staff's HR part, then is made A's manager → holder gm → Verification
public function test_an_inactive_unit_and_a_closed_account_are_climbed_past(): void;   // unit A inactive; then active with headA's account closed
public function test_the_board_is_no_step(): void;                   // a unit under BOD, BOD given a manager → gm, not them
public function test_a_changed_post_strands_nothing(): void;
// staff in Review with headA; A's manager becomes staff2's colleague X → holder X at once, headA none
// A's manager removed → settleAll → Verification · HR's manager removed → settleAll → Approval
// HR's manager's account closed only → stays in Verification (H3)
public function test_nobody_decides_their_own(): void;               // clerk2 in Verification is made HR's manager → settleAll → Approval
public function test_one_who_became_general_manager_is_closed(): void;   // headB's → NotIssued, NoManager
public function test_both_parts_already_in_move_on_by_the_daily_run(): void;   // status forced back to Entry with both parts in → settleAll → Review
public function test_holders_cost_the_same_for_one_and_for_ten(): void;
```

- [ ] **Step 2: Run.** `php artisan test --filter="EvaluationStepsTest|PartSubmitTest"`. Expected: FAIL, `EvaluationSteps` not found.
- [ ] **Step 3: Implement.** `EntryService::submit()` calls `settle()` in place of leaving the status. Its test expects Review for `staff` now.
- [ ] **Step 4: Run** the filter, then `tests/Feature/Performance`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 2: Passing and returning

**Files:**
- Create: `Controllers/StepController.php`, `Requests/PassRequest.php`, `Requests/ReturnRequest.php`
- Modify: `Services/EvaluationRoute.php`, `Services/EntryPeople.php`, `Services/CycleDeadlines.php`, `Services/EntryReminders.php`, `Services/PartPresenter.php`, `Enums/EvaluationPart.php`, `routes.php`
- Test: `tests/Feature/Performance/EvaluationRouteTest.php`, `EntryPeopleTest`, `EntryNotificationTest`

**Interfaces:**
- Produces:
  - `POST /evaluations/{evaluation}/pass {reason?}` → `{id, status, status_label}`, «تم اعتماد الخطوة.». Review → Verification; Verification → Approval, or Not issued (`NotEnoughCriteria`) when `result` is null and it was never published (H10). HR's manager on an overdue review needs `reason` (H5), recorded on `ReviewPassedOn`. Approval is never passed here.
  - `POST /evaluations/{evaluation}/return {parts: ['manager'|'hr'], reason}` (reason 5–1000) → the same shape, «أُعيد التقييم.». From Review, Verification or Approval, by the holder. Clears the named parts' `*_submitted_at` (keeping `*_submitted_by`), `result`, `band` and `weights_scored`; sets `entry_due_on`; status Entry; `Returned {parts, reason, from}`. From Approval it also sets `supplementary`.
  - `EvaluationRoute::pass(PerformanceEvaluation, User, ?string $reason): PerformanceEvaluation`, `::returnParts(PerformanceEvaluation, User, array $parts, string $reason): PerformanceEvaluation`, `::isReviewOverdue(PerformanceEvaluation): bool`.
  - `EvaluationRoute::completeCycle(int $cycleId): void`: the cycle in Entry with no evaluation left that is not over → Completed. Called after every act that ends one.
  - `CycleDeadlines::of(PerformanceEvaluation): string` — the later of the division's and its own `entry_due_on`. `EntryPeople::passedUpTo()`, `EntryReminders` and `PartPresenter::heading()` use it, and no longer look only at cycles in Entry: a reopened evaluation's cycle is completed (Task 8).

**Messages:** not the holder → 403 «هذا التقييم لا ينتظر قرارك.»; an overdue review without a reason → `reason` «السبب مطلوب.»; a part nobody is asked for → `parts` «هذا الجزء غير مطلوب في هذا التقييم.».

- [ ] **Step 1: Write the failing tests.**

```php
public function test_the_whole_route(): void;        // staff: headA passes → Verification; hrHead passes → Approval; holders and events in order
public function test_only_the_holder_decides(): void;   // headA1, headB, gm, clerk1, staff and an administrator → 403 on pass and return in Review
public function test_a_step_is_taken_once(): void;      // headA passes twice → the second 403; one Reviewed event
public function test_an_overdue_review_is_moved_on_by_hrs_manager(): void;
// 5 review days from 04-05: on 04-10 hrHead → 403; on 04-11 without a reason → 422; with one → Verification, ReviewPassedOn holds it; headA could still pass on 04-11
public function test_too_few_weights_end_at_verification(): void;   // 03, 07, 08 «غير متاح» (55) → hrHead passes → NotIssued, NotEnoughCriteria
public function test_the_last_one_completes_the_cycle(): void;
public function test_a_returned_part_is_submitted_again(): void;
// headA returns the manager's part → Entry; HR's part still in; headA1 sees the scores as a draft, changes one, submits → Review again, result new
public function test_both_parts_may_be_returned_at_once(): void;
public function test_a_return_goes_through_every_step_again(): void;   // returned from Approval by gm → Entry → Review → Verification → Approval; supplementary true
public function test_returning_gives_new_days(): void;
// returned 04-20 → due 04-30; on 04-30 headA may not enter staff's part, on 05-01 may; the reminder and passed-up messages follow those dates
public function test_whoever_took_over_may_submit_again(): void;   // headA had submitted late; returned → headA and headA1 may both enter
public function test_a_scorer_without_the_permission_now_may_not(): void;
public function test_a_whole_evaluation_returns_one_part(): void;   // gm on hrHead's: parts ['hr'] → 422; ['manager'] → Entry
```

- [ ] **Step 2: Run.** `php artisan test --filter="EvaluationRouteTest|EntryPeopleTest|EntryNotificationTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** The manager's branch of `entering()` gains `manager_submitted_by = me` for an evaluation in Entry; HR's already allows its scorers.
- [ ] **Step 4: Run**, then `tests/Feature/Performance`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 3: Opening an evaluation, and the lists

**Files:**
- Create: `Services/EvaluationReaders.php`, `Services/EvaluationDetail.php`
- Modify: `Services/EvaluationLists.php`, `Services/PerformanceNotes.php` (`mayRead`), `Controllers/EvaluationController.php`, `Requests/EvaluationsIndexRequest.php`, `routes.php`, `database/seeders/PermissionSeeder.php`, `app/Modules/Auth/Support/PermissionReach.php`
- Test: `tests/Feature/Performance/EvaluationReadTest.php`, `EvaluationListTest`, `NoteTest`, `PermissionSeederTest`, `PermissionReachTest`

**Interfaces:**
- Permission `performance.evaluations.view` «الاطلاع على تقييمات الأداء», in `ROW_SCOPED`, through the evaluation's stored unit.
- Produces:
  - `EvaluationReaders::seesWork(User): Builder` — المدير العام, HR's manager, the permission's scope, and what waits on the user's decision; `::openable(User): Builder` — those, plus the ones under the unit they manage that are not issued or have an approved version, whatever their status now. Never the user's own.
  - `EvaluationDetail::of(PerformanceEvaluation): array` — **the shape a version stores too**: `{unit, division, job_title, employed_from, employed_to, scheduled_days, leave_days, work_share, evaluator, submitted: {manager, hr}, training_need, weights_scored, result, band, band_label, rules, criteria}`. A criterion: `{criterion, code, label, weight, manager, hr}`, each side null or `{proposed, figures, score, not_available, reason, entered_by}`. People and units are `{id, name}` as they read now, so a stored one never moves.
  - `GET /evaluations/{evaluation}` →
    `{heading…, status, status_label, not_issued_reason, parts: {manager|hr: {asked, submitted, submitted_at, submitted_by}}, withheld, work, published, moved, evidence, notes, history, can}`:
    - `work`: `EvaluationDetail` with submitted parts only, for `seesWork`, while not published; null otherwise.
    - `withheld`: true when H7 hides `work`; `evidence`, `notes` and `history` are then empty.
    - `published`: `{number, approved_at, detail}` of the last version, or null. Null here until Task 4.
    - `moved`: for whoever verifies, criteria 01 and 03 whose live proposal or figures differ from the stored: `[{criterion, proposed, figures}]` (§8). Compared without regard to key order: MySQL reorders JSON.
    - `history`: `[{type, label, by, at, reason}]`, never scores.
    - `can`: `{pass, pass_needs_reason, return, reopen, decide_review, confirm_review}`.
  - `GET /evaluations?view=awaiting_me` → rows `{heading…, step: 'review'|'late_review'|'verification', since, result, band}`, oldest first. المدير العام's approvals are in the batches, not here.
  - `GET /evaluations?view=unit&status=&cycle_id=&division_id=&search=` → `openable`, rows `{heading…, status, status_label, result, band}`; result and band from the last version for those who do not see the work, and null while withheld.

- [ ] **Step 1: Write the failing tests.**

```php
#[DataProvider('readers')]
public function test_who_opens_it_at_each_status(EvaluationStatus $status, array $open): void;
// staff's; V and W manage nobody and score nothing, V with the permission over A, W over B:
// Entry → gm withheld, hrHead and V with the submitted parts · Review → headA, hrHead, gm, V
// Verification and Approval → hrHead, gm, V · NotIssued → headA1 and headA too, with work null · never W, headB, clerk1, staff
public function test_entry_shows_no_score_to_whoever_may_enter(): void;
// clerk1's HR part in, headA1's not: V = headA with the permission, gm, and clerk2 with it → withheld, no score anywhere in the JSON
public function test_a_draft_is_shown_to_nobody_else(): void;        // hrHead reads staff's in Entry: manager null, submitted false
public function test_nobody_opens_their_own(): void;                 // every person, with the permission company-wide: 403 on their own, absent from unit and awaiting_me
public function test_the_administrator_opens_but_decides_nothing(): void;   // 200, every `can` false
public function test_the_verifier_sees_what_moved(): void;           // a check-out corrected after submission → moved names 1; nothing for headA
public function test_history_holds_reasons_and_no_scores(): void;
public function test_awaiting_me_follows_the_steps(): void;          // headA: staff, staff2; hrHead after a pass; 04-11 hrHead also has them as late_review
public function test_the_unit_list_filters_and_counts_agree(): void;
public function test_lists_cost_a_fixed_number_of_queries(): void;
public function test_whoever_opens_it_in_full_opens_its_notes_files(): void;
```

- [ ] **Step 2: Run.** `php artisan test --filter="EvaluationReadTest|EvaluationListTest|NoteTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** `awaiting_me` filters the statuses in SQL, resolves holders once, then pages by the ids kept.
- [ ] **Step 4: Run**, then `tests/Feature/Auth`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 4: The batch, and publication

**Files:**
- Create: `Models/PerformanceEvaluationVersion.php`, `Enums/VersionOrigin.php` (`Approval 1, Review 2, Reopening 3`), `Services/Publication.php`, `Services/Batches.php`, `Controllers/BatchController.php`, `Requests/ApproveBatchRequest.php`, `database/migrations/Performance/2026_12_20_110000_create_performance_evaluation_versions_table.php`
- Modify: `Models/PerformanceEvaluation.php` (`versions()`, `currentVersion()` by the highest number), `Services/EvaluationReaders.php`, `Services/EvaluationRoute.php`, `routes.php`, `AppServiceProvider` and the two audit classifications
- Test: `tests/Feature/Performance/BatchTest.php`, `EvaluationReadTest`

**Interfaces:**
- Migration `performance_evaluation_versions`: `evaluation_id`, `number`, `origin`, `weights_scored`, `result` decimal(4,1), `band`, `snapshot` json, `approved_by` (user, null on delete), `approved_at`, `acknowledged_at` null; unique (`evaluation_id`, `number`).
- Produces:
  - `Publication::publish(PerformanceEvaluation $locked, VersionOrigin, User $by): PerformanceEvaluationVersion` — the version, `TaskLocks::lockThrough(employee, quarter's last day)`, status Published.
  - `PerformanceEvaluation::standing(): ?PerformanceEvaluationVersion` — the current version, or null when the status is NotIssued: what everyone outside the route reads.
  - `GET /batches?cycle_id=` (المدير العام only, else 403 «هذه الصفحة للمدير العام.») → batches with anything in or before Approval: `[{cycle, division: {id, name}, ready, waiting, pending, supplementary}]`, the ready first. `waiting` = in Approval, `pending` = before it and not supplementary.
  - `GET /cycles/{cycle}/batches/{division}` → the same plus `stamp`, `bands` (band → count of those waiting), `previous_bands` (the quarter before, the same division, by current versions) and `evaluations: [{id, employee, unit, job_title, result, band, will_be_issued, supplementary, previous_result}]`.
  - `POST /cycles/{cycle}/batches/{division}/approve {stamp}` → `{published, not_issued}`, «تم اعتماد N تقييماً.».
  - `Batches::stamp()`: sha1 over the sorted `id:result:status_since` of those waiting.

**Order inside `approve`:** lock the division's evaluations in Approval by id → المدير العام → ready → stamp → each published, or closed `NotEnoughCriteria` when `result` is null → `Approved` or `NotIssued` events sharing one `batch` uuid → `completeCycle`. One failure rolls back all.

**Messages:** not ready → 422 «لم تكتمل هذه الدفعة بعد. بقي N.»; nothing waiting → «لا تقييمات بانتظار اعتمادك في هذه الإدارة.»; stamp → «تغيّرت الدفعة منذ فتحتها. راجعها ثم اعتمدها.».

- [ ] **Step 1: Write the failing test.**

```php
public function test_a_batch_waits_for_its_last_evaluation(): void;   // A holds headA, headA1, staff, staff2; three in Approval → ready false, pending 1, approve 422
public function test_approving_publishes_the_batch(): void;
// four versions numbered 1, all Published, one uuid on the events; B and HR untouched; the cycle completes after the last division
public function test_a_batch_that_changed_must_be_seen_again(): void;   // a supplementary one arrives after the GET → 422, nothing published
public function test_a_batch_is_approved_once(): void;                  // the second → «لا تقييمات…»; one version each
public function test_one_returned_and_the_rest_approved(): void;
// gm returns staff's → the batch stays ready with three → approved; staff's comes back → a batch of one, supplementary, approved alone
public function test_approval_locks_the_quarters_tasks(): void;         // staff's task due 03-20 locked; one due 04-10 not; an evaluation closed as not issued locks none
public function test_without_hrs_manager_the_batch_closes_what_is_not_issued(): void;
public function test_only_the_general_manager(): void;                  // everyone else and an administrator → 403 on the three
public function test_a_version_does_not_move(): void;
// after publication: a rule version, a leave, a unit renamed, headA1 replaced → GET /evaluations/{id} `published` identical, names included
public function test_managers_read_the_published_version(): void;       // headA1 and headA: published.detail with both sides of 02, work null
public function test_a_leaver_is_published_too(): void;
public function test_a_failure_publishes_nothing(): void;               // a `creating` listener on the version model throws on the third → no version, no lock, all in Approval
public function test_previous_bands_are_last_quarters(): void;
```

- [ ] **Step 2: Run.** `php artisan test --filter="BatchTest|EvaluationReadTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** The snapshot is `EvaluationDetail::of()` plus `steps: {review, verification, approval}`, each `{id, name, at}` or null, from the events since the last version.
- [ ] **Step 4: Run**, then `tests/Feature/Auth` and `tests/Feature/Tasks`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 5: Improvement plans

**Files:**
- Create: `Models/ImprovementPlan.php` (table `performance_improvement_plans`), `Enums/PlanStatus.php` (`Open 1, Ended 2, Cancelled 3`), `Services/ImprovementPlans.php`, `Controllers/PlanController.php`, `Requests/PlanTaskRequest.php`, `database/migrations/Performance/2026_12_20_120000_create_performance_improvement_plans_table.php`
- Modify: `Services/Publication.php`, `app/Modules/Tasks/Services/TaskCreation.php`, `app/Modules/Tasks/Models/Task.php`, the tasks' row and detail resources, `routes.php`, the morph and audit classifications
- Test: `tests/Feature/Performance/ImprovementPlanTest.php`, `tests/Feature/Tasks/TaskTest.php` or its creation test

**Interfaces:**
- Migration: `evaluation_id` unique, `employee_id`, `opened_on`, `ends_on`, `status`; and `tasks.improvement_plan_id` null, null on delete.
- Produces:
  - `ImprovementPlans::follow(PerformanceEvaluation, ?float $result): ?ImprovementPlan` — opens, reopens, cancels or leaves the plan as the result asks (H13); returns it when newly opened. `Publication` calls it, and so does the closing of one not issued. No plan for a leaver.
  - `ImprovementPlans::endsOn(Quarter $evaluated, string $today): string` — the first quarter end after the one evaluated with 30 days or more left.
  - `ImprovementPlans::endThose(string $today): int` — open and past their end → `Ended`.
  - `TaskCreation::create(User, array $input, array $files = [], ?int $improvementPlanId = null)`. The id never comes from the general request.
  - `GET /plans?state=open|empty|ended&search=` → those of the people under the caller's unit; المدير العام, HR's manager and the view permission as in Task 3. Row: `{id, employee, unit, cycle, opened_on, ends_on, status, tasks_count}`. Never the caller's own, and never the result to anyone who may not open the evaluation.
  - `GET /plans/{plan}` → the row plus `tasks: [{id, title, due_date, status, status_label, outcome}]` and `can_add_task`.
  - `POST /plans/{plan}/tasks` — `StoreTaskRequest`'s fields without `assignee_id`, `due_date` at most `ends_on`.
  - A task's resources gain `improvement_plan: {id, label: 'ضمن خطة التحسين'}`, null without one or when it is cancelled.

**Messages:** past the plan → `due_date` «الموعد يجب أن يكون ضمن مدة الخطة (حتى DATE).»; not open → 422 «هذه الخطة ليست مفتوحة.»; who may not assign → the tasks module's own refusal.

- [ ] **Step 1: Write the failing test.**

```php
public function test_a_result_under_fifty_opens_a_plan(): void;       // 49.9 → open; 50.0 → none
#[DataProvider('ends')]
public function test_the_plans_end(string $publishedOn, string $endsOn): void;
// Q1 2027: 2027-04-25 → 2027-06-30 · 2027-05-31 (30 days left) → 2027-06-30 · 2027-06-01 (29) → 2027-09-30 · 2027-09-15 → 2027-12-31
public function test_a_manager_adds_a_task(): void;                   // headA1 → an ordinary task with the plan's id, counted by TaskPerformance, labelled; headA may too; headB → 403
public function test_a_task_stays_inside_the_plan(): void;
public function test_the_general_task_form_cannot_name_a_plan(): void;   // POST /api/tasks with improvement_plan_id → created without it
public function test_empty_plans_are_listed(): void;                  // hrHead state=empty → the one with no task; a cancelled task leaves it empty
public function test_the_employee_never_reaches_their_plan(): void;
public function test_a_plan_ends_with_its_tasks_shown(): void;
public function test_a_leaver_gets_no_plan(): void;
```

- [ ] **Step 2: Run.** `php artisan test --filter="ImprovementPlanTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run**, then `tests/Feature/Tasks` and `tests/Feature/Auth`. Expected: PASS, the tasks' tests unedited but for the added field.
- [ ] **Step 5: Checkpoint.**

---

### Task 6: The employee

**Files:**
- Create: `Controllers/MyEvaluationController.php`, `Services/MyEvaluations.php`, `Services/PerformanceCard.php`
- Modify: `app/Modules/Me/routes.php`, `app/Modules/Me/Services/MySummary.php`
- Test: `tests/Feature/Performance/MyEvaluationTest.php`, `tests/Feature/Me/MySummaryTest.php`

**Interfaces:**
- Produces:
  - `GET /api/me/evaluations` → newest cycle first: `[{id, cycle: {id, label}, issued, result, band, band_label, published_at, acknowledged_at, review}]`. One with a `standing()` version → `issued: true`; one not issued → `issued: false` and the rest null, with `message` «لم يصدر تقييم عن هذا الربع.»; one in progress with neither is absent. `review`: null until Task 7.
  - `GET /api/me/evaluations/{evaluation}` → the same row. Another's, or one in progress → 404.
  - `POST /api/me/evaluations/{evaluation}/acknowledge` → the row, «تم تسجيل اطلاعك.»; a second press changes nothing and answers the same.
  - `PerformanceCard::for(User): array{to_enter: int, awaiting_me: int, batches: int, empty_plans: int, unacknowledged: int}`, under `performance` in `/api/me/summary`. Zeros, never null. `to_enter` is the manager's and HR's parts together.

- [ ] **Step 1: Write the failing test.**

```php
public function test_only_the_result_and_band(): void;
// exactly the keys above; the JSON of both reads holds none of: scores, reason, notes, figures, weight, proposed, submitted, approved_by
public function test_nothing_before_publication(): void;       // in each status up to Approval → [] and 404
public function test_not_issued_is_said_without_its_reason(): void;
public function test_acknowledging_is_recorded_once(): void;   // acknowledged_at unmoved by a second press; one Acknowledged event
public function test_anothers_is_not_found(): void;            // headA asking for staff's, hrHead with every permission → 404
public function test_the_home_card(): void;                    // headA1 on 04-03: to_enter 2; headA with two in Review; gm with a ready batch; staff with one published
public function test_the_card_costs_a_fixed_number_of_queries(): void;
```

- [ ] **Step 2: Run.** `php artisan test --filter="MyEvaluationTest|MySummaryTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** The card counts through `EntryPeople`, `EvaluationSteps`, `Batches` and `ImprovementPlans`, so it never disagrees with the lists.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 7: The review request

**Files:**
- Create: `Models/ReviewRequest.php` (table `performance_review_requests`), `Enums/ReviewState.php` (`Deciding 1, Confirming 2, Closed 3`), `Services/ReviewRequests.php`, `Controllers/ReviewRequestController.php`, `Requests/AskReviewRequest.php`, `Requests/DecideReviewRequest.php`, `Requests/SendBackRequest.php`, `database/migrations/Performance/2026_12_20_130000_create_performance_review_requests_table.php`
- Modify: `Services/EvaluationSteps.php`, `EvaluationReaders`, `EvaluationLists`, `MyEvaluations`, both route files, the morph and audit classifications
- Test: `tests/Feature/Performance/ReviewRequestTest.php`

**Interfaces:**
- Migration: `evaluation_id` unique, `version_id`, `reason` text, `state`, `changed` boolean null, `decision_reason` text null, `decided_scores` json null, `decided_by` (employee), `decided_at`, `sent_back_note` text null, `confirmed_by`, `closed_at`.
- Produces:
  - `POST /api/me/evaluations/{evaluation}/review-request {reason}` (10–2000) → the row, «وصل طلبك.». Its `review` in Task 6's row: `{can_request, until, state: null|'open'|'closed', changed}`; `until` = publication's company date + the rule's days, that day included. Never the decision's reasons or who decided.
  - `EvaluationSteps::reviewDeciders(Collection): array<int, ?int>`: `managerAbove`, المدير العام and HR's manager included; when nobody is above the submitter, المدير العام; with that post vacant, HR's manager. `::needsConfirming(PerformanceEvaluation): bool` — false when the decider is HR's manager, the employee is, HR's manager submitted the manager's part, or the post is vacant (H14).
  - `POST /evaluations/{evaluation}/review-request/decide {change: bool, reason, scores?: {manager|hr: {criterion: {score, reason}}}}` → `{state, changed, result, band}`, «تم تسجيل القرار.».
  - `POST …/confirm` «تم إغلاق الطلب.»; `POST …/send-back {note}` «أُعيد الطلب.».
  - `awaiting_me` gains `step: 'review_request'|'review_confirm'`; `GET /evaluations/{id}` gains `review_request` with everything, for whoever opens it but the employee.
- A change closes through `Publication::publish(…, VersionOrigin::Review, …)` after the scores are written with `entered_by` the decider. Upheld: no version.

**Messages:** past `until`, or not `standing()` → 422 «انتهت مهلة طلب المراجعة.»; asked before → «طلبت مراجعة هذا التقييم من قبل.»; `change` with nothing different → «لم تتغيّر أي درجة.»; a lower result → «طلب المراجعة لا يخفض النتيجة.»; 03 under three tasks → «لا درجة لهذا المعيار: المهام أقل من الحد.».

- [ ] **Step 1: Write the failing test.** `staff` published on 2027-04-25.

```php
public function test_asking_within_the_days_and_once(): void;        // 05-02 → accepted; 05-03 → 422; a second → 422, after a republication too
public function test_an_upheld_result(): void;                       // headA upholds → hrHead confirms → closed, changed false, one version, the employee's row says so
public function test_a_changed_result_makes_a_version(): void;
// headA raises 04 (manager) and 06 (hr) → result unchanged until hrHead confirms → version 2, origin Review; version 1 untouched; acknowledged again
public function test_it_never_lowers_the_result(): void;             // one up and one down netting −0.1 → 422; netting 0 → accepted
public function test_not_available_may_be_scored_and_not_the_reverse(): void;
public function test_sent_back_and_decided_again(): void;
#[DataProvider('deciders')]
public function test_who_decides_and_whether_one_is_enough(string $person, string $decider, bool $confirmed): void;
// staff: headA, yes · headA1: gm, yes · headA: gm, yes · clerk1: hrHead, no · headPerf: gm, no (hrHead submitted it) · hrHead: gm, no
public function test_only_the_decider_then_hrs_manager(): void;      // everyone else 403 at each state; staff too
public function test_a_result_lifted_to_fifty_cancels_its_plan(): void;
public function test_the_employee_sees_no_reasons(): void;
```

- [ ] **Step 2: Run.** `php artisan test --filter="ReviewRequestTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** Deciding computes the result with `EvaluationResult` over the changed rows without storing them; confirming computes it again under the lock.
- [ ] **Step 4: Run**, then `tests/Feature/Performance`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 8: Reopening

**Files:**
- Create: `Services/Reopening.php`, `Requests/ReopenRequest.php`
- Modify: `Services/CycleStart.php` (the row of one person, and `reasonNotIssued()`, shared), `Controllers/StepController.php`, `routes.php`
- Test: `tests/Feature/Performance/ReopeningTest.php`

**Interfaces:**
- `POST /evaluations/{evaluation}/reopen {reason}` (5–1000) → `{id, status, status_label}`, «أُعيد فتح التقييم.». By HR's manager; for their own, and while the post is vacant, المدير العام. From Published or NotIssued.
- `Reopening::reopen(PerformanceEvaluation, User, string $reason): PerformanceEvaluation` — status Entry, `supplementary`, `entry_due_on` as a return's, both submissions, result, band, weights and `not_issued_reason` cleared, scores kept as the draft, `Reopened {reason}`. The cycle stays as it is. Its publication has the origin `Reopening`.

**Messages:** in progress → 422 «هذا التقييم ما زال في مساره.»; an open review request → «أغلق طلب المراجعة أولاً.»; not issued and still so → «ما زال السبب قائماً: LABEL.».

- [ ] **Step 1: Write the failing test.**

```php
public function test_everyone_else_reads_the_last_version(): void;
// staff's published 80.0, reopened, headA1 submits 2s: staff, headA1 and headA still read 80.0; hrHead and gm read both work and published
public function test_it_ends_as_a_new_version(): void;               // through the whole route → version 2, origin Reopening, batch supplementary, cycle still Completed, acknowledged again
public function test_the_right_to_a_review_is_used_once(): void;     // unused before → may ask again after republication
public function test_one_not_issued_is_read_again(): void;
// leave cancelled → share 70 → reopened with its evaluator; share still 40 → refused with «أيام العمل أقل من الحد الأدنى»
// no manager before, a unit given since → evaluator, unit and division filled
public function test_a_published_one_withdrawn_needs_the_general_manager(): void;
// reopened, 55 of the weights → hrHead passes → Approval, not closed; gm approves → NotIssued; staff's row says so; its plan cancelled; version 1 kept
public function test_who_reopens(): void;                            // hrHead; gm only for hrHead's; with the post vacant gm for all; others and an administrator 403
public function test_a_late_reopened_part_passes_up(): void;         // in a Completed cycle: past its own days headA may enter, and is told
```

- [ ] **Step 2: Run.** `php artisan test --filter="ReopeningTest|CycleStartTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run**, then `tests/Feature/Performance`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 9: Notifications and the daily run

**Files:**
- Create: `Services/RouteReminders.php`
- Modify: `Services/PerformanceNotifier.php`, `app/Shared/Support/NotificationEventCatalogue.php`, `app/Console/Commands/SendPerformanceReminders.php`, the services of Tasks 2, 4, 5 and 7
- Test: `tests/Feature/Performance/RouteNotificationTest.php`

| Type · label | To | Body |
|---|---|---|
| `performance.returned` · أُعيد إليك تقييم | who submitted the part; one message if both were theirs | «تقييم NAME: REASON» (cut at 200) |
| `performance.awaiting_decision` · تقييمات تنتظر قرارك | each holder, daily on their working days, while any waits: reviews, overdue reviews (HR's manager), verifications, review requests, ready batches' evaluations | «العدد: N.» |
| `performance.published` · صدر تقييمك | the employee, with an active account and still employed | «تقييمك عن CYCLE متاح الآن.»; from version 2, or withdrawn, «تحدّث تقييمك عن CYCLE.» |
| `performance.review_requested` · طلب مراجعة تقييم | who decides; again when sent back | «ورد طلب مراجعة تقييم NAME.» / «أُعيد إليك طلب مراجعة تقييم NAME.» |
| `performance.review_decided` · انتهت مراجعة التقييم | the employee; who submitted the manager's part | «أُغلق طلب مراجعة تقييم CYCLE.» / «أُغلق طلب مراجعة تقييم NAME.» |
| `performance.plan_opened` · خطة تحسين | the employee's manager; weekly while empty | «فُتحت خطة تحسين لـNAME. أضف إليها مهمة واحدة على الأقل.» |

`performance:daily`, in order: `EvaluationRoute::settleAll()`, `ImprovementPlans::endThose()`, the entry reminders, then the digest, then the plans' reminders. The weekly one goes on the manager's first working day from each seventh day after `opened_on`, worked out from the dates, nothing stored.

- [ ] **Step 1: Write the failing test.**

```php
public function test_one_digest_a_day_whatever_waits(): void;        // headA with staff, staff2 and a review request → one message, 3; none on Friday; none when nothing waits
public function test_the_digest_agrees_with_the_lists(): void;       // for every person: the number = awaiting_me total + their ready batches' waiting
public function test_returned_tells_who_submitted(): void;           // both parts → headA1 and clerk1, one each; a taken-over part → headA
public function test_published_carries_no_result(): void;            // body and data hold no number but the year; a leaver is sent nothing
public function test_nothing_is_sent_when_the_batch_fails(): void;
public function test_a_review_tells_its_decider_and_then_the_employee(): void;
public function test_an_empty_plan_is_reminded_weekly(): void;       // opened 04-25: 05-02, 05-09…, not after a task is added
public function test_a_vacancy_is_settled_before_the_digest(): void; // A's manager removed → hrHead is told that same morning, not nobody
```

- [ ] **Step 2: Run.** `php artisan test --filter="RouteNotificationTest|EntryNotificationTest"`. Expected: FAIL.
- [ ] **Step 3: Implement.** A result changed by a review sends `review_decided` only, not `published` as well.
- [ ] **Step 4: Run**, then `tests/Feature/Auth`. Expected: PASS.
- [ ] **Step 5: Checkpoint.**

---

### Task 10: End to end, and the documents

**Files:**
- Test: `tests/Feature/Performance/FullQuarterTest.php`
- Modify: `docs/API_DOCUMENTATION.md` (§23.11 on; §2's permission; §5's notifications; §10's quick reference; `/api/me/summary`), `docs/START_HERE.md`, the spec (§9.4–§9.6, §10, §11, §12, §14 where a decision changed them; H1–H17 in §17; G1 marked as ended), `postman/Alraqi-ERP.postman_collection.json` (inserted without reformatting)
- Create: `docs/manual-test-scenarios/performance-route.md`

- [ ] **Step 1: Write the test.** One quarter for the fixture's company through the API only: started, entered, one part late and taken over, one returned from each step, batches approved, one acknowledged, one review changed, one reopened, the second quarter started. It asserts at the end: every evaluation over; the cycle Completed; version numbers; every employee's own row; each quarter's tasks locked; that no response to an employee held a score or a reason.
- [ ] **Step 2: Run it.** `php artisan test --filter=FullQuarterTest`. Expected: PASS. A failure here is a defect of an earlier task: fix it there, with a test in that task's file.
- [ ] **Step 3: Write the documents.** The deploy: `migrate`; `PermissionSeeder`; give `performance.evaluations.view` to whoever in HR reads evaluations; HR's manager and المدير العام need active accounts.
- [ ] **Step 4: Walk it over HTTP** on a throwaway SQLite file outside the repository, following the manual scenarios. Expected: each as written.
- [ ] **Step 5: Check the migrations' MySQL grammar** as piece 2 did: compile each migration's statements with the MySQL grammar, without connecting to the owner's database. Expected: no error, no name over 64 characters.
- [ ] **Step 6: Run the whole suite and Pint.** `php artisan test` (about 8 minutes) and `vendor/bin/pint --test`. Expected: all pass.

## Closing

One independent reviewer reads the whole branch against the spec, this plan and the Review Focus; then one fix pass, each fix with a test seen failing first; then the suite again.
