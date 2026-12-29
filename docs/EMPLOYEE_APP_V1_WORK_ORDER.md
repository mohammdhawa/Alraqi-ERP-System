# Employee App v1 on the ERP — the work order

> ⚙️ **Status 2026-11-09: §4.1–§4.8 are built; the real import (§4.9), the app
> (§4.10, slices 0–7 of 0–8 merged) and the pilot (§4.11) are not finished.** §8
> is the running record.
>
> Planned 2026-10-05 with a **pilot release by Sunday 2026-11-01**, legacy still
> running and still the record of pay, and a company-wide cutover around
> **2026-12-01** after a reconciled month. Those dates stopped being binding on
> 2026-10-16 (§5).
>
> **Read this first, then** [`LEGACY_TO_ERP_MAPPING.md`](LEGACY_TO_ERP_MAPPING.md)
> (what every legacy table, route and permission becomes),
> [`EMPLOYEE_APP_REQUIREMENTS.md`](EMPLOYEE_APP_REQUIREMENTS.md) (the app spec,
> analysed 2026-09-21) and [`START_HERE.md` §10](START_HERE.md) (Batch 3, the
> importer). Written as the handoff into a fresh session, so nothing here depends
> on remembering a conversation.
>
> **State of the tree when this was written:** branch `phase_1` at `74a4ab7`,
> 485 tests passing (2026-09-28), no open gaps. Uncommitted: today's edits to
> `START_HERE.md` (the payslip-snapshot rule and §11 question 6) and an
> unfinished `docs/manual-test-scenarios/` (only its README exists).

---

## 1. What v1 is

**Decision 25 (ratified by the project owner, 2026-10-05).** The Employee App
moves onto the ERP, and the order of the merge changes to get it there:

- The Flutter app `../doc_approval` is **kept and re-pointed** at the ERP — not
  rewritten. It is ~24,600 lines and already does attendance, leave, documents,
  notifications and login. ⚙️ Done as a copy in a new repository,
  `../alraqi-erp-app` (§8, 2026-10-26).
- `../Raqi-App` (the legacy backend) is retired module by module, as the merge
  plan always said.
- **The approvals engine is built generic, with leave as its first consumer**
  and documents as its second in November. This reverses Stages 2 and 3 of
  `legacy-system-merge-plan.md` §3 for leave and attendance, and keeps the rule
  that made that order: **one approval implementation, not two.**
- **v1 is a pilot, not a cutover.** It ships to a pilot group at the end of
  October while legacy keeps running for everyone, including the pilot group's
  pay. Legacy goes dark only after the Stage 3 exit criterion — a full month on
  the ERP, reconciled against legacy — which this work order keeps exactly as
  written.

### In v1

| Area (spec) | v1 |
|---|---|
| حساب الموظف — home | Name, photo (if the import has one), job title, unit, employee number, **direct manager**, today's attendance state, leave balance, unread notifications and pending requests. Salary card `null` |
| الدوام والحضور | Check in/out with GPS + selfie, offline queue, history by day |
| الإجازات | Request with type, reason and **attachment**; balance; the two-step chain (direct manager → مدير الموارد); cancel |
| الطلبات — as approver | My pending approvals; approve / reject with a note — **in the app and in the dashboard** (decided 2026-10-14, §8) |
| الملف الوظيفي | Read-only profile from `/api/me/profile` |
| الإشعارات | In-app list + FCM push for the v1 event catalogue |
| Account | Login by employee number, forced first-login password change, my sessions, log out a device |

### Not in v1, and why

| Area | When | Why |
|---|---|---|
| الراتب | Stage 4 | No payroll exists to read from |
| تقييم الأداء | unowned | No stage builds it (`EMPLOYEE_APP_REQUIREMENTS.md` §5.1) |
| العقود والمستندات، "قرأت ووافقت" | November | Documents move onto the approvals engine after leave |
| Documents tab | November | Hidden in the v1 build; the pilot keeps the legacy app for documents |
| السلف، العهد | out of scope | Ratified as إدارة المالية's, not HR's (2026-09-22) |
| Contracts, certificates, experience | later | No record exists (§5.8–§5.9) |
| متأخر، عطلة | depends on D4, D5 | No shift time and no holiday calendar exist in either system |

---

## 2. Already decided — do not re-open

| # | Decision | Where |
|---|---|---|
| 10, 11 | No legacy identifier in the domain schema; the importer keys on its own staging table | `START_HERE.md` §9 |
| 13 | من لا يرى لا يكتُب — pay-field writes need the read permission | §9 |
| 14, 18, 19 | Manager scope = whole subtree; scope lives on the grant; out-of-scope = 403 | §9, GAP-3 work order |
| 15 | `ManagementChain`: climb past a vacancy or past the requester, end at المدير العام, manual reassignment stays | §9 |
| 17 | An employee sees their own classification axes in full | §9 |
| 21–24 | A scoped grant confers only what enforces its scope; the subset rule | §9 |
| — | Every employee gets an account; login is the employee number; first password is forced to change | `EMPLOYEE_APP_REQUIREMENTS.md` §7.1, built 2026-09-23 |
| — | The leave chain is the direct manager, then مدير الموارد, then done | `EMPLOYEE_APP_REQUIREMENTS.md` §4.2 |
| 25 | This work order's shape (§1) | here, 2026-10-05 |

---

## 3. Decisions needed

Each has a recommended default. ~~**The "blocks" column is the latest date the
answer can arrive without moving the release.** A default not overruled by that
date is built as written.~~

⚙️ **Withdrawn 2026-10-16** (project owner, §8): a default is **not** built
because its date passed. Each decision is put to the project owner and
answered before the piece that rests on it is built. The "blocks" dates are
kept for the record only.

✅ **Answered 2026-10-16** — D2, D3, D4, D5, D6, D7, D9, D12, D13 through
[`DECISION_ROUND_ATTENDANCE_LEAVE.md`](DECISION_ROUND_ATTENDANCE_LEAVE.md); the
answers and what each changes are §8's entry of that date. In short: **D2**
collapse / skip with a reason · **D3** no flag, every active employee with an
account · **D4** no "late" · **D5** no holiday calendar, and no weekly day off ·
**D6** current unit · **D7** selfie files three months, records forever, legacy's
cleanup left alone · **D9** yes · **D12** as planned · **D13** 15 days, per-person
allocations by HR. ⚙️ **D8 and D11 were taken by the app's design** (§8,
2026-10-26): the legacy Firebase project reused, the application id
`tech.alraqi_company.erp`.

✅ **D10 answered 2026-10-19** by the project owner: **shown** — the employee
sees their own full pay block from day one (decision 17), against the
recommended default below. See §8, "§4.8 built".

| # | Question | Recommended | Blocks |
|---|---|---|---|
| **D1** | Fresh ERP accounts for everyone, legacy passwords not carried? | **Yes** — legacy has no employee number to match on, and the identifier is new anyway (`EMPLOYEE_APP_REQUIREMENTS.md` §7.1) | Oct 14 (importer) |
| **D2** | When step 1 and step 2 of the leave chain are the same person? | Collapse into one step; record the other `skipped` with a reason | Oct 21 (approvals) |
| **D3** | Who records attendance? | Every active employee with an account, no flag. If HR names exemptions, they become a fact on `employees`, not on the account | Oct 14 (attendance) |
| **D4** | Is there a shift start time, so "late" means something? | If HR gives one time for everyone: store it in config and show متأخر. If not: v1 ships without متأخر | Oct 21 |
| **D5** | A public holiday calendar in v1? | **Yes**, small: a `public_holidays` table HR fills, behind the `isChargeableDay()` hook legacy already has. Otherwise عيد counts as absence and as a leave day | Oct 14 |
| **D6** | Scope on attendance/leave rows: the employee's current unit, or the unit at the time? | **Current unit**, as GAP-3 does for employees. Drop legacy's ownership snapshots | Oct 14 |
| **D7** | How long are selfie files kept? | Keep records forever (payroll input). Selfie files: a retention limit HR chooses (e.g. 6 months), deleted by a command that keeps the row. **And stop legacy's monthly `attendance:cleanup` now** — it deletes the month the reconciliation needs | Oct 26 |
| **D8** | Reuse the legacy Firebase project? | **Yes** (merge plan, open decision 2) | Oct 21 |
| **D9** | `client_uuid` on attendance submissions? | **Yes**; nullable, so legacy-format submissions still land | Oct 14 |
| **D10** | Does v1 show the employee their pay criteria? | **Hide the pay block in v1.** Decision 17 stands, but every axis must be HR-checked per person before 242 people read it, and that review is not done by Nov 1 | Oct 26 |
| **D11** | Separate app id for the ERP build? | **Yes** — a new `applicationId` (and iOS bundle id), so pilot users run both apps side by side. Also retires `com.example.doc_approval`, which no store accepts | Oct 21 |
| **D12** | The pilot group, and how legacy stays complete for pay | Technical department + HR, about 15–25 people. They **check in on both apps** for the pilot month. Leave is filed **only in the ERP**, and HR mirrors each approved one into legacy as an HR excuse (legacy already has the endpoint) | Oct 21 |
| **D13** | Default annual leave allocation | 15 days, as legacy's `config/leave.php` says — confirm against the workbook | Oct 21 |

---

## 4. The build, in order

Each piece leaves the suite green and Pint clean on its own. Tests port with the
code: every legacy feature test named below gets an ERP twin against ERP
employees, departments and RBAC — **a port is not a copy** (merge plan §2).

### 4.1 Batch 3 groundwork — the importer's prerequisites

From [`START_HERE.md` §10](START_HERE.md), unchanged:

- **Termination disables the account** — an `employees.status` change to
  terminated sets `users.is_active = false` in a model hook, on every path. Not
  built today (`Employee.php` never touches it).
- **The importer's staging table** — source row → employee id (decision 11).
- **The workbook column map**, which also answers the three source questions in
  `EMPLOYEE_APP_REQUIREMENTS.md` §7.2 (photo, contract dates, certificates).

### 4.2 The office-tier artefact → HR

The filtered list of the intake form's 114 office rows (~70–80 survive), as a
file HR reviews. **Sent in week 1.** HR's turnaround is the critical path of the
whole month; nothing else in it waits on a person.

### 4.3 Sessions, devices, push — `app/Modules/Auth`, `app/Shared`

Mapping §7 and §8.

- `refresh_tokens` gains `device_name`, `platform`, `last_used_at`.
- `GET /api/auth/sessions`, `DELETE /api/auth/sessions/{id}`,
  `POST /api/auth/logout-all`.
- `device_tokens` + `POST/DELETE /api/me/device-tokens`; revoking a session
  deletes its push token.
- The FCM transport, fed by notification creation. `POST
  /api/auth/notifications/read-all`.
- A `NotificationEventCatalogue` in the `AuditEventCatalogue` pattern, with the
  v1 events from mapping §8.

### 4.4 The employee importer — Batch 3 proper

`START_HERE.md` §10 and `EMPLOYEE_APP_REQUIREMENTS.md` §7.1 C, unchanged:
idempotent and re-runnable on the staging table; reports instead of absorbing
(`#N/A`, blank units, ShamCash not 16 digits, managers the tree disagrees with);
accounts for active employees only; temporary passwords as an artefact HR
distributes and written nowhere else; restores soft-deleted accounts instead of
inserting beside them; a dry-run mode.

### 4.5 Attendance — `app/Modules/Attendance`

Mapping §4. The table on `employee_id`, selfies on a private disk, `client_uuid`
and `source`, `config/attendance.php` ported, `checkout-reminder` and
`auto-close` ported, `cleanup` **not** ported. ⚙️ **2026-10-16:** no
`public_holidays` and no `attendance_check` flag (D5, D3); a new selfie-file
retention command (three months, the record stays — D7); `auto_close_at` 23:59
everywhere.

Self-service: `POST /api/me/attendance`, `POST /api/me/attendance/sync` (legacy's
`records[]` + `selfies[]` structure; `type` is an int, `1`/`2`, by the house
standard C26 — parity audit C-6), `GET /api/me/attendance`. HR/manager: records, daily,
monthly and per-employee reports, absent-today, correct a check-out, reject and
un-reject — all row-scoped per GAP-3.

Tests to port: `AttendanceCheckInOutTest`, `AttendanceCheckoutAuthorizationTest`,
`AttendanceEmployeeBreakdownTest`, `AttendanceFilterAndReportTest`,
`AttendanceMonthlyReportTest`, `AttendanceQueryControlsTest`,
`AttendanceRejectionTest`, `AttendanceScheduleCommandsTest`,
`AttendanceSyncErrorLeakageTest`, `WorkingCalendarTest`. **Not**
`AttendanceExportTest` — XLSX export is a dashboard feature and waits.

### 4.6 Approvals — `app/Modules/Approvals`

Mapping §6. `approvals`, `approval_steps` (sequential and parallel through
`step_order`), `approval_reassignments`; `submit`, `act`, `reassign`,
`pendingFor`; completion hook on the subject; notifications on each transition.
Acting is by being the step's `approver_id`, not by permission. D2 decides the
collapse rule.

Designed against its four known consumers — leave now; documents, purchase
requests and payroll approval later — not against leave alone (merge plan §5).

⚙️ **Two clients act on it** (2026-10-14, §8): a manager approves leave in the
Flutter app **or the dashboard**. Nothing in the engine changes for that —
acting is by being the step's approver, whichever client sends it — but the
API must serve a dashboard approvals inbox, and the dashboard needs that inbox
and a request screen to act from.

### 4.7 Leave — `app/Modules/Leave`, on the engine

Mapping §5. Types (+ `requires_attachment`), balances, requests, HR excuses,
cancel, return-to-work; ⚙️ **2026-10-16:** the nine live types, sick leave
**not** deducting and requiring a medical report, the chain resolved (direct
manager → مدير الموارد) — §8; attachments through a shared polymorphic `attachments`
table on the private disk, which documents reuse in November.

Tests to port: `LeaveTypeTest`, `LeaveBalanceManagementTest`,
`LeaveRequestSubmissionTest`, `LeaveRequestSequentialApprovalTest`,
`LeaveApprovalReassignmentTest`, `LeaveExcuseTest`,
`LeaveExcuseCancellationTest`, `LeaveReturnToWorkTest`, `LeaveRegisterTest`,
`LeaveRequestQueryControlsTest`.

### 4.8 The `/api/me` surface

`EMPLOYEE_APP_REQUIREMENTS.md` §6: `profile`, `summary` (cards degrade to
`null`), `attendance`, `leave-balance`, `leave-requests`, `approvals`,
`device-tokens`. No `permission:` middleware; every query resolves through the
caller's own `employee_id`. The pay block follows D10.

⚠️ **The gate conflict in §6.1 of the requirements is the trap here.**
`EmployeeResource` decides the pay block on `hr.employees.viewSalary` alone. The
self path must show it (when D10 allows) **without** granting that permission —
which would show everyone's. Same class, two callers, decided by *who the row
is about*, with a test that a self-viewer still cannot read a colleague's pay.

### 4.9 Batch 4 — the real import

HR review rounds (correct the source, re-run, the staging table prevents
duplicates), then the import: 242 active + 223 terminated, accounts for the
active, credential list to HR. Stage 1's exit criterion, unchanged.

### 4.10 The Flutter app — `../alraqi-erp-app`

⚙️ Built as slices 0–8 in its own repository (§8, 2026-10-26), not in
`../doc_approval`. The order below is the original plan.

Mapping §11, in its order: the single-flight refresh interceptor first, because
without it the app logs everyone out every 15 minutes; then tokens, login and the
forced password change; the envelope; the new app id (D11); remove the approver
picker; leave attachments; `client_uuid`; the employee shape; home and profile;
push registration; hide documents.

⚠️ **Test the refresh race on a device, not only in unit tests:** open the app
after more than 15 minutes idle with an offline queue waiting, so the sync and
the screen load both hit `401` at once. One refresh must happen, and the session
must survive.

The login field takes the Kobo id — digits only, a numeric keyboard (`KOBO_EMPLOYEE_NUMBER_DESIGN.md`, 2026-10-24).

### 4.11 The pilot release

Build, distribute to the D12 group, hand HR the credential list, and run the
first-login flow with the pilot in one sitting so nobody is stuck at the
password change.

---

## 5. The calendar

⚙️ **Not binding since 2026-10-16** (project owner: "it was just a try"). The
target is a professional, complete v1, not a date: work goes in dependency
order, and the fallback below — shipping without attendance — is withdrawn.
The table is kept as the original estimate.

| Week | Dates | Backend | App / people |
|---|---|---|---|
| **1** | Oct 5–11 | 4.1 termination hook, staging table, workbook map · 4.3 sessions and devices | **4.2 tree artefact to HR** · D1, D3, D5, D6, D9 answered |
| **2** | Oct 12–18 | 4.4 importer · 4.5 attendance | HR review round 1 · app: refresh interceptor, login, envelope |
| **3** | Oct 19–25 | 4.6 approvals · 4.7 leave · 4.8 `/api/me` | HR review round 2 · app: leave, attachments, app id · D2, D4, D8, D11–D13 answered |
| **4** | Oct 26–Nov 1 | 4.9 real import · fixes | App on devices · **4.11 pilot release** |
| — | November | Documents onto the engine · whole-company parallel run | Export legacy's November figures before Jan 1, when its cleanup deletes them (unless D7 stops the cleanup first) |
| — | ~Dec 1 | Cutover; legacy read-only | Every phone on the ERP build |

**If week 2 slips:** ship v1 with profile, leave and approvals, and add
attendance one week later. Attendance is the riskiest piece and the pilot can
keep using legacy for it.

**Tight, and said plainly:** this is two module ports, a new engine, the importer
and an app migration in four weeks for one developer. The slack is the
fallback above, not overtime.

---

## 6. Exit criteria

**v1 pilot (Nov 1):**

- Every pilot user has logged in on the ERP build and changed their password.
- A pilot user can check in and out online and offline, and the offline queue
  survives a token expiry.
- A leave request goes direct manager → مدير الموارد → approved, with push
  notifications at each step, and the balance moves.
- No pilot user can read anyone else's attendance, leave or pay through `/api/me`.
- The suite is green and Pint is clean.

**Cutover (~Dec 1)** — the Stage 3 criterion, unchanged: a full month of
attendance on the ERP closes cleanly and reconciles against legacy's figure for
the same month. Plus: every active employee has an account they have logged into
(`EMPLOYEE_APP_REQUIREMENTS.md` §7.1 C — a 95 % rollout is a payroll defect for
the other 5 %).

---

## 7. Risks

| Risk | Mitigation |
|---|---|
| HR review takes longer than two rounds | Tree artefact goes out in week 1; the importer reports instead of blocking, so a partial review still moves |
| Concurrent refresh kills sessions (replay detection) | Single-flight interceptor + an on-device test (§4.10) |
| Legacy deletes the month the reconciliation needs | D7: stop `attendance:cleanup` in legacy now — a one-line schedule change, not a schema change, so the Stage 0 freeze allows it |
| Pilot users' pay goes wrong because legacy missed a leave | D12: HR mirrors approved ERP leaves into legacy as excuses for the pilot month |
| The pay block reaches 242 people before HR has checked it | ~~D10: hidden in v1~~ ⚙️ D10 = shown (2026-10-19): every axis must be HR-checked per person **before Batch 4 runs** (requirements §6.1) — the import's review rounds carry this now |
| Selfies leak | Private disk, authorized endpoint (mapping finding 5) |
| Two apps confuse the pilot | Different app name and icon on the ERP build; a one-page note for the pilot group |

---

## 8. What was decided while building

Record here what building forces, as the GAP-3 work order did in its §8.

### 2026-10-10 — the import reads the October files, and §4.2 was already done

**The source is the October workbook, not February's** (project owner,
2026-10-10). Every count in `START_HERE.md` and `phase-1.5-foundation-truth-up.md`
— 242 active, 223 terminated, the 114 office rows — comes from
`Program_HR_2_2026.xlsx`. The import reads the two newest files instead:

| File | Date | Rows |
|---|---|---|
| `Program_HR_10_2026.xlsx`, sheets `قاعدة البيانات` and `إنهاء عمل` | 2026-10-05 | 185 active, 216 leavers |
| `فصل الانتاجية/Program_HR_9_2026-انتاجية.xlsx`, sheet `قاعدة البيانات` | 2026-09-13 | 52 active (47 production, 5 security) |

Both live under `Downloads/Shared/شركة الراقي/ملف ابو جهاد محدث/برنامج الموارد/`
on the developer's machine. **Production was split into its own workbook in
September**, which is why the main file has none of it; 237 active, not 242.

**§4.2 as written was already done.** The office filter ran on 2026-08-05 when
`DepartmentSeeder` was written (50 offices, the same drop rules). What HR got
instead, on 2026-10-10, is
[`hr-review/org-tree-review-2026-10-10.xlsx`](hr-review/org-tree-review-2026-10-10.xlsx):
the seeded tree with active headcount per unit, every unit name in the October
files the tree does not know, the rows the drop rules absorb, and five questions.
Names only as counts — no personal data. Matched against the seeded tree, all 237
active rows land somewhere: 161 on a unit by name, 70 through the drop rules
(equipment classes, workshops), **6 on units the tree lacks**.

What the October files changed, waiting on HR's answers in that file:

- **A fourteenth division**, `إدارة الجودة والسلامة المهنية` (written
  `…والمهنية` in the source), with `قسم الجودة`, `قسم السلامة المهنية` and
  `مكتب مراقبة الجودة`. Not in the seeder.
- **`إدارة الإمداد والتوريد` changed**: `قسم المحاسبة` is new, and the seeder's
  `قسم المشتريات` is `قسم المشتريات والمبيعات` in the source.
- **`مكتب العقود والمعاملات`** under `قسم العلاقات الخارجية` is new.
- **Leaver statuses are not one value.** `إنهاء عمل` 148, `نقل لصلد` 52,
  `نقل لاصل` 15, `إجازة بدون راتب` 1 — the last is likely `Suspended`, not
  `Terminated`. Active statuses (`متعاقد`, `جماعة`, `يحتاج تثبيت`) are already
  `EmploymentType` cases.
- **76 leavers carry no unit at all**, and the schema requires one.

Any tree change HR confirms goes into `DepartmentSeeder` (and its exact-count
test) **before** the importer runs, not into the importer.

### 2026-10-10 — §4.1 built

- **Termination disables the account**, in `Employee`'s `updated` hook through
  `User::disable()`, which also deletes the account's access and refresh
  tokens — `is_active = false` alone leaves the current access token working
  until it expires. It fires on the *change* to terminated only: a rehire does
  not re-enable the account, and a later edit does not overrule an
  administrator who re-enabled it. `Suspended` leaves the account alone.
  `TerminationDisablesAccountTest`, 8 tests.
  ⚙️ An administrator setting `is_active = false` through `UserService` still
  does **not** end open sessions — pre-existing, outside this item.
  ✅ **Closed 2026-10-16 as GAP-20** (`API_BUILD_STANDARD.md` §12), with the
  same gap on an administrator's password reset.
- **The staging table** is `employee_import_sources`: a namespaced
  `source_key` string, unique, → `employee_id`, plus where it was last read.
  `EmployeeImportSource::employeeFor()` finds soft-deleted employees too, so the
  importer restores instead of duplicating; `remember()` refuses to re-point a
  key at a different person. Not unique on `employee_id` — a rehire has two
  keys. `EmployeeImportSourceTest`, 7 tests.
- **The column map** is [`WORKBOOK_COLUMN_MAP.md`](WORKBOOK_COLUMN_MAP.md). It
  answers the three §7.2 source questions (no photo, no contract dates, one
  certificate) and lists seven decisions. **Two block parts of the importer:**
  what `ID_Sarah` is and how leavers are keyed (it is absent from
  `إنهاء عمل`), and the engineering-rank sub-levels `مشارك2`–`4`, which the
  `EngineeringRank` enum does not have.

### 2026-10-10 — §4.3 built, except the FCM class itself

- **Sessions.** `refresh_tokens` gained `session_id`, `device_name`,
  `platform` and `signed_in_at` — not `last_used_at`: Sanctum already stamps
  `last_used_at` on the access token every request, and the access token is now
  one per session (named `session:<id>`). `signed_in_at` is carried on every
  row because the prune command deletes the first one.
- ⚠️ **Two behaviour changes the clients must know** (API_DOCUMENTATION §3):
  `POST /auth/logout` ends **only the caller's session** (everything is
  `POST /auth/logout-all` now), and signing in on a second device no longer
  deletes the first device's access token — before this, a phone and the
  dashboard signed in as one person evicted each other on every refresh.
- **A pre-existing defect, fixed on the way.** A deliberately ended token was
  marked `revoked`, which replay detection reads as theft. So after a password
  change, the other device's next routine refresh revoked **every** session —
  including the new one the changer had just been given. Ended tokens are now
  deleted; `revoked` means only "rotated". `SessionTest` covers both paths.
- **Device tokens** (`device_tokens`, `POST/DELETE /api/me/device-tokens`) —
  the first routes of a new `Me` module, self-scoped. A token belongs to the
  session that registered it and is deleted when that session ends, by any
  path: logout, logout-all, `DELETE /auth/sessions/{id}`, a password change,
  `User::disable()`, `UserService::delete()`, theft detection.
- **`POST /auth/notifications/read-all`**, and `type_label` on notifications
  from **`NotificationEventCatalogue`** (the 11 v1 events of mapping §8).
- **Push.** `NotificationService::deliver()` dispatches `SendPushNotification`
  after commit; the job resolves the recipients' tokens at send time, sends
  through the `PushTransport` interface and deletes tokens the provider reports
  dead.
- **FCM** (2026-10-11): `FcmPushTransport` on `kreait/laravel-firebase` 6.2
  (legacy runs 5.10 of the same library), bound when `FIREBASE_CREDENTIALS`
  is set, `LogPushTransport` otherwise. Retried only when a send reached no
  device and found no dead token — a partial failure is logged, not retried,
  so nobody gets a push twice. Keeps legacy's `click_action:
  FLUTTER_NOTIFICATION_CLICK` so the re-pointed app routes taps unchanged.
  `FcmPushTransportTest`, 7 tests, Firebase mocked at the `Messaging`
  contract — **a real send has not been tested**; that needs the legacy
  project's service-account JSON on the server (D8, still open) and a
  `queue:work` process, which the ERP has never run before.
- ⚙️ Installing the package also moved `laravel/framework` 12.58 → 12.69 and
  ~45 Symfony/Guzzle/Carbon packages to their locked versions; the suite was
  green before writing any code against it.

### 2026-10-14 — managers approve in the dashboard too; a notification opens where you act

**Decided by the project owner:** a manager can approve leave in the dashboard
as well as in the app. §1's v1 table said the app; it now says both.

**What it adds to the plan** — frontend work, not engine work (§4.6):

- A dashboard **approvals inbox** (my pending steps, from `pendingFor`) and a
  **request screen** showing the request, its chain and its current state, with
  approve / reject / note. Built with §4.6–§4.7, in week 3.
- The request screen shows the **live state**, never a cached one: by the time
  a manager opens it the step may be decided, cancelled or reassigned, and the
  screen says so instead of offering a button that fails.

⚠️ **The calendar does not absorb this for free.** Week 3 already holds the
engine, leave and `/api/me`. If it slips, the §5 fallback applies to the
dashboard inbox first: managers approve in the app for the pilot, and the
dashboard inbox follows.

**A notification opens where its recipient acts** (project owner, same day).
The destination is chosen by the notification's **type** first and its
`reference` second — the same leave request opens the approval screen for the
approver (`approval.step_pending`) and the requester's own request for them
(`leave.approved`). The server sends `type` + `reference` and never a URL;
each client maps them to its own screen, per the "tap opens" contract in
API_DOCUMENTATION §6. A type with no destination opens the notification's
detail window. Approve / reject is never a button on the notification itself.

### 2026-10-14 — HR's answers: the import key, leavers, the صرح file, the ranks

Asked and answered the same day. They unblock §4.4.

| # | Question | HR's answer | What it means |
|---|---|---|---|
| 1 | Is `ID_Sarah` the KoboToolbox `_id` of the employee's «استمارة بيانات الموظفين» submission — the dataset exchanged with شركة صرح? | Yes | **The import key for every active employee is `kobo:<_id>`** in `employee_import_sources` |
| 2 | Does editing an employee keep the Kobo record, or create a new one? | The number is never changed | The key survives HR's corrections between runs |
| 3 | How are leavers keyed? | **Do not import leavers at all, for now** | §4.9 imports the 237 active only. Stage 1's "223 terminated" is deferred; `إنهاء عمل` is not read |
| 4 | May the latest صرح file (`مستقبل صرح 9-2026.xlsx`, 296 records) be a source? | Yes | It supplies what the workbook lacks: national ID, personal photo, mother's name, sons and daughters separately, the full birth date — matched on `_id` (232 of 236 active found) |
| 5 | Are مشارك1–4 approved ranks, at 165 / 180 / 195 / 210? | Yes | Added to `EngineeringRank` as 10–13 |
| 6 | Is plain مشارك a rank of its own? | «لا» — then **corrected by the project owner: مشارك is a rank** | Kept (5). The question was either/or, so «لا» never settled it |
| 7 | Is استشاري still a rank? | «لا» — then **corrected by the project owner: استشاري is a rank** | Kept (8) |
| 8 | Is ركن a rank? | No | Retired; any row holding it moves to استشاري. Nobody holds it |

The engineering ladder is therefore **لا يوجد، متدرب، مراقب فني، مساعد مهندس،
مشارك، مشارك1–4، ممارس، رأي، استشاري** — exactly the list «نظام الرواتب»
prices.

⚠️ **Corrected the same day.** The first reading of answers 6 and 7 removed
مشارك and استشاري; the project owner corrected it. A draft migration that
moved مشارك → مشارك1 and استشاري → رأي had already run on the development
database (never committed, never anywhere else); its two seeded engineers
were put back by hand, and the committed migration retires ركن only.

⚠️ **The صرح file also carries religion, sect, criminal record and ID-card
scans.** The importer reads an explicit allow-list of its columns and nothing
else; none of those four is on it.

**Still to report, not to resolve:** 4 active employees whose `ID_Sarah` is
not in the صرح file, and 1 with no `ID_Sarah` at all. The importer lists them
for HR rather than keying them some other way.

### 2026-10-14 — the production division is not imported; the import is 185 people

**Decided by the project owner**, on the evidence of HR's September monthly
report (`تقارير شهرية/تقرير_الموارد_البشرية_9-2026.pptx`, slide 4), which
lists «إدارة المشاريع الإنتاجية» as **«نقل لصلد»** — transferred out to صلد —
and counts **184** current employees.

- **The import reads `Program_HR_10_2026.xlsx` → `قاعدة البيانات` only: 185
  people.** The production workbook (`فصل الانتاجية/…انتاجية.xlsx`, 52 people)
  is not read. The 237 in the §8 entries above is superseded.
- **184 vs 185 is one hire on 2026-10-03**, after the report — the one row with
  no `ID_Sarah` yet.
- The report's per-division counts match the workbook (77 الآليات الثقيلة,
  21 الأمن والحماية, 9 الإمداد والتوريد, …), and it names the quality division
  «منشأ حديثاً» — confirming the fourteenth division the HR review file raised.
- **The rows the صرح file lacks are new hires:** two September hires came after
  the September صرح export, and one is in the new quality division. The
  importer takes the workbook's fields for them and fills the صرح-only ones
  (national ID, mother's name, photo) on a later run — reported, not refused.
- **Reconciliation target for Stage 4:** September's net payroll, $114,208
  (base $113,699), per the same report.
- The folder `Downloads/HR_changed_Oct2026` (HR's latest edits, located by the
  project owner) holds byte-identical copies of every spreadsheet already used
  — so `Program_HR_10_2026` is confirmed as the latest as of 2026-10-05.

`إدارة المشاريع الإنتاجية` stays in `DepartmentSeeder` for now: a tree change
is HR's to confirm (the review file), and an empty division costs nothing.

### 2026-10-14 — four import decisions by the project owner

| # | Question | Answer | Built / where |
|---|---|---|---|
| 1 | 207 national IDs have 10 digits — restore the leading `0` Excel dropped? | Yes | The importer pads them to 11; the shorter ones and the 2 duplicates are reported |
| 2 | A KoboToolbox API token to download the photos in the صرح file? | No | **No photo is imported.** ⚠️ **The app needs a photo upload from day one** — §4.8 gains `POST /api/me/photo` into `employee_documents` (personal photo), and §4.10 a picker on the profile screen; home shows initials until one is uploaded |
| 3 | The opening posting's title: the one they started with, or today's? | The one they started with | ⚙️ **Superseded 2026-10-15 by option B** (the entry below the handoff): one posting with today's title, the starting one kept as text in `legacy_job_title` |
| 4 | `اللقب` and `مكان الراتب` — needed in v1? | Yes | **Built:** `employees.nickname` (identity, ungated) and `employees.payroll_location` (pay-gated, read and write). `EmployeeNicknameAndPayrollLocationTest` |

### 2026-10-15 — HANDOFF: §4.4 importer, core built; reader, command and one decision left

⚙️ **Done the same day** — the reader, the command, option B and the dry run
are in the next entry. This one is kept for the record.

**Read this first in a new session.** State of the tree: branch `phase_1`,
**618 tests passing, Pint clean**, everything below committed —
`3506ea8` adds **`openspout/openspout` ^4.28** (for reading the workbooks and
writing HR's files), `f8e7e14` the importer core. The only untracked path is
`docs/manual-test-scenarios/`, the project owner's own draft — leave it alone.

**Built, all in `app/Modules/HR/Import/`:**

| Piece | What it does | Tests |
|---|---|---|
| `ArabicText` | `key()` folds spelling variants for comparison; `clean()` trims for storage | via the others |
| `UnitResolver` | division/section/office → department by **path**, August drop rules, one-level fallback with a warning, unknown division → no unit + `error` | `Import/UnitResolverTest` (12) |
| `EmployeeRowMapper` → `MappedRow` | one workbook row + its صرح record → `employees` attributes + issues. صرح **allow-list** `SARH_COLUMNS`. Applies the guard's cross-field rules itself (rank on non-engineer, wives when not married, `اتفاق` without amount) so one value never refuses a row. Omits unknown counts (NOT NULL DEFAULT 0) | `Import/EmployeeRowMapperTest` (28) |
| `EmployeeImporter` → `ImportReport` | `run(rows, sarhById, dryRun, sourceFile, sourceSheet)`: key `kobo:<ID_Sarah>`; create / `correct()` / restore; per-row transaction; drops a national ID or Sham Cash someone else holds; job titles deduped by key; opening posting's `legacy_workplace` / `legacy_manager_name`; accounts via `UserService` with a 10-char readable temporary password returned **only** in `credentials()`; dry run = whole run rolled back | `Import/EmployeeImporterTest` (14) |
| `Employee::correct()` | a change to unit/title/grade saved as a **correction** — amends the open posting, no نقل داخلي invented. Used by re-runs | `EmployeeCorrectionTest` (4) |

**Left to build, in order:**

1. **The reader** — openspout, behind a small interface: rows of one sheet as
   *sheet row number → header → value*, header row given (row 3 for
   `قاعدة البيانات`, row 1 for the صرح file), headers trimmed, empty column A
   ignored, dates as `DateTimeImmutable`. Plus `sarhById` keyed by the digits of
   `_id`.
2. **The command** `hr:import-employees {workbook} {--sarh=} {--dry-run}
   {--report=} {--credentials=}`: reads, runs, writes the report (xlsx, one row
   per source row: row, name, outcome, employee number, issues — Arabic, RTL)
   and, only on a real run, the credentials file. **The passwords go to that
   file and nowhere else** — not the report, not stdout, not the log.
3. **A dry run against the real October files**, report reviewed with the
   project owner before any real run. Sources: `Downloads/Shared/شركة الراقي/
   ملف ابو جهاد محدث/برنامج الموارد/…Program_HR_10_2026.xlsx` (sheet
   `قاعدة البيانات`, 185 rows) and `…/استقبال وتعديل شركة صرح/مستقبل صرح
   9-2026.xlsx`.

**One decision open — the starting title (question 3 above).** The workbook
gives the title someone *started* with and the one they hold *now*, but not
when it changed. Options put to the project owner on 2026-10-14, not yet
answered:

- **A.** Two postings: starting title from `hire_date` until the import date,
  current title from the import date (reason تعديل مسمى وظيفي). The boundary
  date is invented and flagged in the report.
- **B. (recommended)** One posting with the current title; the starting title
  kept as text on it, as `legacy_workplace` / `legacy_manager_name` already are
  (a `legacy_job_title` column on `employee_assignments`). No invented date.

Until answered, the importer writes the current title and ignores
`المسمى الوظيفي بداية التعيين`.

**Still owed by HR, not blocking:** what `التمييز بحسب التقييم` holds (not
imported until answered); confirmation of the tree changes in the review file
(quality division, Supply's sections).

### 2026-10-15 — §4.4 reader and command built; option B; the first dry run

**The starting title: option B** (project owner, 2026-10-15). One opening
posting with today's title; `المسمى الوظيفي بداية التعيين` is kept beside it as
text in a new `employee_assignments.legacy_job_title` — import-only, like
`legacy_workplace` and `legacy_manager_name`, returned by the posting resource,
written by no endpoint, not deduped into `job_titles`. No boundary date is
invented.

**Built** (all under `app/Modules/HR/Import/` unless named):

| Piece | What it does | Tests |
|---|---|---|
| `WorkbookReader` → `OpenSpoutWorkbookReader` | One sheet as *sheet row number → header → value*; header row given; trimmed headers; headerless columns skipped; **a formula reads as the value Excel saved** (see below); an Excel error is a `CellError`, not a blank; with a column list, only those columns are read and a missing one fails the read | `Import/OpenSpoutWorkbookReaderTest` (9), on a real xlsx |
| `EmployeeRowMapper::WORKBOOK_COLUMNS` | The 37 workbook headers the mapper reads and nothing else — not the pay values, not the warnings. The reader refuses a sheet missing one, so a column HR renames fails the run rather than importing blank | via the mapper tests |
| `EmployeeRowMapper::sarhById()` | The صرح records keyed by the digits of `_id`, cut to `SARH_COLUMNS` on the way in | `Import/EmployeeRowMapperTest` (+5) |
| `ImportReportWriter` | The report (sheet الملخص + one row per source row in السطور: row, name, outcome, employee number, Kobo id, issues — RTL, filterable) and the credentials file. On a dry run a new employee's number is left blank: the rollback takes it back | via the command test |
| `hr:import-employees` (`app/Console/Commands/ImportEmployees.php`) | `{workbook} --sarh= --dry-run --report= --credentials= --force` (+ `--sheet`, `--sarh-sheet`). Report defaults to `storage/app/private/hr-import/` (git-ignored) | `Import/ImportEmployeesCommandTest` (8) |

**The passwords.** A real run **refuses to start** without `--credentials`, and
refuses a path that already exists (an earlier run's file may hold passwords HR
has not handed out). It asks before writing unless `--force`. The passwords go
to that file only: the command test reads them back and checks they are absent
from the report and from the console output.

⚠️ **Found while building — the workbook's key columns are formulas.**
`السوية التنظيمية`, `نوع النشاط`, `الخبرة` and `الخطورة` are `XLOOKUP`/`IFS`
formulas into another table. openspout returns the formula *text* from
`getValue()`; the reader takes the saved result instead. Read naively, every
row would have imported with no grade, no activity and no hazard pay — and
reported it only as "unknown value". Both October files hold **no** error cells
today.

**The dry run** — `Program_HR_10_2026.xlsx` → `قاعدة البيانات` with `مستقبل صرح
9-2026.xlsx`, against the development database, which it left unchanged.
Counts only; the report itself has names and ID numbers and stays out of git.

| Outcome | Rows |
|---|---|
| would be created | 184 |
| skipped | 1 — the 2026-10-03 hire with no `ID_Sarah` |

| Issue | Rows | Whose to fix |
|---|---|---|
| **error** — division `إدارة الجودة والسلامة والمهنية` not in the tree; imported **with no unit** | 1 | HR's tree confirmation (the review file) → `DepartmentSeeder`, then a re-run corrects it |
| section not in the tree → placed on the division: `قسم المشتريات والمبيعات` ×2, `قسم المحاسبة` ×1 (Supply), `القسم التقني` ×1 | 4 | same |
| office not in the tree → placed on the section: `مكتب العقود والمعاملات`, `قسم الصيانة` under `رحبة الصيانة` | 2 | same |
| governorate not recognised (a town or a foreign address) — the address is kept as written | 16 | HR, or leave |
| national ID not 11 digits after the leading-0 rule — not recorded | 12 | HR |
| a wives count on someone not married — dropped | 7 | HR |
| birth date (صرح) disagrees with the workbook's birth year | 6 | HR |
| **the same national ID on two rows** / **the same Sham Cash on two rows** — the second row's is dropped; the message names the first row | 2 / 2 | HR |
| not in the صرح file (new hires) — no national ID, mother's name or children yet | 3 | the next صرح export |
| name not three words — split, please check | 4 | HR |
| contact column holds something that is not a phone number | 2 | HR |
| *for the record:* an equipment class in `المكتب` → `قسم السائقين` (the August drop rule) | 51 | nobody |

**Before the real run:** the project owner reviews the report
(`storage/app/private/hr-import/employee-import-20261015-dry-run.xlsx` on the
developer's machine); HR confirms the tree changes, which go into
`DepartmentSeeder` and its exact-count test first; HR fixes what it chooses to
in the workbook; then a fresh dry run, then the real one with `--credentials`
pointing outside the repository.

⚙️ The development database has `legacy_job_title` (migrated 2026-10-15).

### 2026-10-16 — quality over the date; legacy is the foundation

**Decided by the project owner:**

1. **The calendar is not binding** (§5), and **no decision is defaulted by
   date** (§3). Each open decision is asked and answered before the piece
   resting on it is built. Order is by dependency and risk.
2. **Attendance, leave and approvals are built on the legacy system's logic
   and workflows** — the same core behaviour, ported onto ERP employees,
   departments and RBAC, then improved and extended. This is what §4.5–§4.7
   already said ("a port is not a copy"); it is now the explicit rule: **read
   the legacy implementation first**, keep its behaviour unless a change is
   agreed, and record every deliberate difference here.

**The order from here:**

1. ✅ **GAP-20** — an administrator's disable or password reset now ends every
   session (`API_BUILD_STANDARD.md` §12). Closed 2026-10-16.
2. **A decision round** on what attendance, leave and approvals rest on —
   D2–D7, D9, D12, D13 — asked with the legacy behaviour in front of the
   project owner: [`DECISION_ROUND_ATTENDANCE_LEAVE.md`](DECISION_ROUND_ATTENDANCE_LEAVE.md),
   14 questions, opened 2026-10-16. D7 (stop legacy's monthly `attendance:cleanup`) first, because
   every month it runs deletes history the cutover reconciliation needs.
3. **Working calendar and attendance (§4.5)** — the holiday calendar first,
   because attendance and leave both count working days through it.
4. **The approvals engine (§4.6)** — a written design reviewed before code: it
   serves leave now and documents, purchases and payroll later.
5. **Leave (§4.7)**, then **`/api/me` (§4.8)**.
6. **The real import (§4.9)** whenever HR's review rounds finish; nothing above
   waits on it.

### 2026-10-16 — no data moves from legacy

**Decided by the project owner.** No legacy record is imported — not leave
history, balances, attendance, approvals, notifications or the audit trail.
Legacy is the foundation for how the modules **work** (the entry above), not a
source of data. The ERP's people come from HR's workbook (§4.4); everything else
starts empty.

What it changes:

- `legacy_user_links` (mapping §2) is not built, and mapping §12's table of
  what moves is superseded.
- Leave balances at the switch, and leave already approved in legacy for later
  dates, become questions for the project owner — Q6 of
  [`DECISION_ROUND_ATTENDANCE_LEAVE.md`](DECISION_ROUND_ATTENDANCE_LEAVE.md).
  Q4 (allocations) and Q11 (legacy's cleanup) were reworded to match; the
  question about legacy requests with no leave type is gone.
- The merge plan's open question on the legacy audit trail is answered: not
  migrated.
- The parallel run's comparison of one month in both systems stays a check, not
  an import.

### 2026-10-16 — the decision round, answered

All 14 questions of
[`DECISION_ROUND_ATTENDANCE_LEAVE.md`](DECISION_ROUND_ATTENDANCE_LEAVE.md) were
answered by the project owner; that file is closed. **Legacy stays the reference
for every rule not named below.** No workflow change or default beyond these is
introduced without agreement.

**The answers, and what each means for the build:**

| Q | Answer | Built as |
|---|---|---|
| 1 | **B** | Approvers are **resolved**, never chosen: step 1 the direct manager (`ManagementChain`), step 2 the manager of the unit coded `HR`. The app's approver picker goes; `approver_ids` / `manager_id` are not accepted |
| 2 | **A / A** (D2) | A step resolving to the same person as the step before it is recorded `skipped` with its reason; a step resolving to the **requester** is `skipped` with its reason. So مدير الموارد's own leave is approved by المدير العام alone. Checked at submission, in the engine, for every consumer |
| 3 | nine types; sick **not** deducting; medical report required | Seed the live nine (`attendent_execused` → `attendance_excused`, Arabic name kept), each with its live flags **except** `sick.deducts_balance = false`. `requires_attachment` true for `sick` only |
| 4 | **A** (D13) | `config('leave.annual_days') = 15`; a `leave_balances` row per person and year carries HR's own allocation and adjustment |
| 5 | keep | HR excuses as legacy: approved at once, no approval, cancellable when filed in error, only for `for_excuses` types |
| 6 | **B / B** | No import. HR enters an **opening adjustment** per person; future leave is **re-filed** and approved again — see the procedure below |
| 7 | **B** (D3) | No eligibility flag. Every active employee with an active account may record attendance and is expected to |
| 8 | no weekly day off; **no** holiday calendar (D5) | `working_days` all seven, as legacy. No `public_holidays` table |
| 9 | **A** (D4) | No "late". The check-in window stays open, as legacy |
| 10 | keep all four | Reminder 17:00; auto-close **23:59** as both the config value **and** the code fallback (legacy's code fell back to 22:00); check-out refused within 60 minutes; no check-in during approved leave |
| 11 | files 3 months; legacy untouched (D7) | Records are never deleted. Selfie **files** on a private disk, served only through an authorised endpoint, deleted after three months by a scheduled command that keeps the row and records that the file was purged. Legacy's `attendance:cleanup` is not touched |
| 12 | approved (D9) | `client_uuid`, nullable, `unique(employee_id, client_uuid)`; a repeat returns the saved record with success; a submission without one behaves as legacy |
| 13 | **A** (D6) | Attendance and leave rows carry no unit snapshot; visibility follows the employee's current unit through GAP-3 scope |
| 14 | as planned (D12) | Pilot: attendance in both apps, leave only in the ERP, HR mirrors approved ERP leave into legacy as excuses |

**Where the ERP now deliberately differs from legacy** — each one agreed, each
one a test that names it:

1. Approvers resolved, not chosen (Q1), with the collapse and self-skip rules (Q2).
2. Sick leave does not deduct, and needs a medical report (Q3).
3. `attendent_execused` is `attendance_excused` (Q3).
4. No `attendance_check` flag (Q7).
5. Records kept forever; selfie files private and kept three months (Q11).
6. A retried offline submission succeeds instead of erroring (Q12).
7. No unit snapshot on rows; scope follows the current unit (Q13).
8. One closing time, 23:59, with no 22:00 fallback (Q10).
9. No data imported (the entry above).

**Consequences accepted with these answers** — written down so they are not
rediscovered as bugs:

- **An Eid, or any holiday, is an ordinary working day.** No check-in that day
  counts as absent, and a leave spanning it consumes a day of balance — exactly
  as legacy does today. `EMPLOYEE_APP_REQUIREMENTS.md` §5.5 notes payroll will
  read absences, so the holiday calendar is **deferred, not dropped**: it comes
  back as a change request before Stage 4 payroll, behind the
  `isChargeableDay()` hook legacy already provides.
- **The app's day states in v1** are حاضر / غياب / إجازة, plus missing
  check-out. متأخر and عطلة from the spec (requirements §1) are not shown.
- **Every leave request reaches مدير الموارد** — about 60 a month at legacy's
  rate.

**The transition procedure (Q6, Q14 — implementation clarifications E2, E6).**
The risk is one leave counted twice: once in the opening balance HR enters, and
again when the same leave is re-filed. The rules:

1. **Each employee has a switch date**: the day they start filing leave in the
   ERP — the pilot's start for pilot users, the company cutover for everyone
   else. Nobody has two.
2. **The opening adjustment is taken from leave already TAKEN**, not from
   legacy's remaining balance: *allocation − days of approved leave dated before
   the switch date*. Legacy-approved leave dated **on or after** the switch date
   is **not** subtracted — it is re-filed in the ERP and deducted there. (Read
   from legacy: remaining balance **plus** the days of its approved leave from
   the switch date on.)
3. **Pending legacy requests** are decided or withdrawn in legacy before the
   switch date, then re-filed in the ERP if still wanted.
4. **For pilot users only, while legacy is still the record of pay:** when a
   re-filed leave is approved in the ERP and HR mirrors it into legacy as an
   excuse (Q14), HR first **cancels the legacy original** — otherwise legacy
   counts it twice.
5. **The cutover date itself** is an operational decision still owed by the
   project owner; nothing in the build waits on it.

**Next, in dependency order** (the 2026-10-16 entry above, adjusted): the
attendance module (§4.5) — there is no working calendar to build first, since
D5 is no — then the approvals engine (§4.6, written design reviewed before
code), then leave (§4.7), then `/api/me` (§4.8).

### 2026-10-16 — §4.5 attendance, slice 1 built: recording

The design is [`ATTENDANCE_BUILD.md`](ATTENDANCE_BUILD.md): three slices, each
green on its own. **Slice 1 — recording — is built**; slices 2 (oversight) and
3 (schedules) are next.

**Built**, in `app/Modules/Attendance/` with the routes in `Me/routes.php`:

| Piece | What | Tests |
|---|---|---|
| `attendance_records` | The event log, on `employee_id` (restrict), no unit snapshot (D6), `client_uuid` unique per employee (D9), `source`, `selfie_purged_at` (D7), soft deletes, legacy's indexes | — |
| `config/attendance.php` + `Support\AttendanceCalendar` | Legacy's keys and values; the fallbacks equal the shipped values, so 23:59 everywhere (Q10); `isChargeableDay()` kept as the hook a holiday calendar would use | `Attendance/AttendanceCalendarTest` (10) |
| `Services\AttendanceService` | Legacy's check-in / check-out rules and messages under a lock on the **employee** row; the retried `client_uuid` returns the saved row (Q12); the selfie stored privately only after the rules pass (Q11) | `Attendance/AttendanceCheckInOutTest` (28) |
| `Services\AttendanceSyncService` | The offline queue, entry by entry; only an `AttendanceException`'s message is echoed, everything else is logged and reported generically | `Attendance/AttendanceSyncTest` (12) |
| `Services\AttendanceRecordQuery` | The employee's own list with legacy's filters and its "today by default" | `Attendance/MyAttendanceRecordsTest` (8) |
| `Contracts\ApprovedLeave` → `NoApprovedLeave` | Attendance asks about leave through a contract it owns; the Leave module will bind its own, so the dependency runs Leave → Attendance only | via the check-in tests, with a fake |
| `attendance.records.view` | Seeded now because the audit trail needs a gate for the new type; **company-only** until slice 2 enforces its row scope (GAP-15) | `PermissionSeederTest`, `PermissionReachTest` |

**703 tests passing, Pint clean.** The idempotent retry and the leave guard
were each verified to fail with their code disabled.

**Found while porting:**

- **Carbon 3's time difference is signed**; legacy (Carbon 2) relied on it being
  absolute. Ported naively, every check-out would have carried negative hours.
  The order is now explicit, and the hours tests pin it.
- **Legacy's code fallbacks disagreed with its config** (22:00 vs 23:59 for the
  close, 06:00–17:00 vs open for the window). The ERP's fallbacks are the
  shipped values.
- **`START_HERE.md` §7 and `API_DOCUMENTATION.md` §10 had stale endpoint counts**
  since §4.3; both now say 50 routes, checked against `route:list`.

**For the project owner — read from the decisions, not decided by them:**

1. **A suspended employee cannot record attendance** (422) but can read their
   history. Q7 says "all active employees"; a suspension is not active.
2. **A `recorded_at` in the future is accepted**, as in legacy — a phone with a
   wrong clock can check in for tomorrow. Kept unchanged, because no change was
   agreed. A one-line guard if you want it.

Both are listed in [`ATTENDANCE_BUILD.md`](ATTENDANCE_BUILD.md) §4.

### 2026-10-16 — §4.5 attendance, slice 2a built: oversight of records

Committed before it: the decision round (`39b323d`) and slice 1 (`eb8ac35`).

**Built** ([`ATTENDANCE_BUILD.md`](ATTENDANCE_BUILD.md) §5):

| Piece | What | Tests |
|---|---|---|
| `GET /api/attendance/records` | Legacy's list and filters, plus who (employees, units **with their subtree**, a name or staff number), the refusal reason and the receipt window; row-scoped by the employee's current unit (D6); the person and the acting accounts embedded (C31), no per-row queries | `Attendance/AttendanceRecordsOversightTest` (15) |
| `PATCH …/{record}/checkout` | The forgotten check-out: the check-in untouched, a corrected check-out with hours, the missing flag cleared, no gap guard | `Attendance/AttendanceCheckoutCorrectionTest` (10) |
| `PATCH` / `DELETE …/{record}/reject` | Legacy's refusal and undo: one batch per decision, the day's check-out refused with its check-in, the undo restoring exactly that decision and refusing to collide with a re-recorded day; the employee notified of a refusal in the same transaction | `Attendance/AttendanceRejectionTest` (17) |
| the selfie endpoints | `/api/me/attendance/{record}/selfie` (own only, a colleague's id is 404) and `/api/attendance/records/{record}/selfie` (in reach) — streamed, `private, no-store` | `Attendance/AttendanceSelfieTest` (6) |
| `AttendanceRecordPolicy` + permissions | `attendance.records.view` / `.correct` / `.reject`, each its own grant, all three now row-scoped | `PermissionSeederTest`, `PermissionReachTest` |

**751 tests passing, Pint clean, 56 routes.** The list's scope filter and the
policy were each verified to fail their tests when disabled.

**Kept from legacy, deliberately:** the list defaults to today; refusing a
check-in takes the day's check-out with it; undoing a refusal sends nothing.
**Different from legacy, by the house standard:** 15 rows a page, not 25; the
`working_day` flag beside the list is gone (every day is a working day, Q8);
`type` / `reason` are ints. **Hardened, behaviour otherwise unchanged:**
correcting a check-out now takes the employee lock, as recording does, and a
refused check-in "needs no correction".

**One question for the project owner:** undoing a refusal notifies nobody, as
legacy — though the 2026-10-05 mapping planned a notification for it
([`ATTENDANCE_BUILD.md`](ATTENDANCE_BUILD.md) §4).

**Next: slice 2b** — the daily, monthly and per-employee reports and
absent-today.

### 2026-10-16 — §4.5 attendance, slice 2b built: the reports

Committed before it: slice 2a (`ae54d76`).

**Built** ([`ATTENDANCE_BUILD.md`](ATTENDANCE_BUILD.md) §5;
[`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) §14):

| Piece | What | Tests |
|---|---|---|
| `GET /api/attendance/report` | Legacy's daily board: seven disjoint sections, a refused day listed only when not put right and not covered by leave, the check-out of the same refusal paired by batch | `Attendance/AttendanceDailyReportTest` (12) |
| `GET /api/attendance/report/monthly` | One row per expected employee, legacy's counts and totals; leave clipped to the window and counted in working days, a worked day never also a leave day; the row filters recompute the totals | `Attendance/AttendanceMonthlyReportTest` (13) |
| `GET /api/attendance/report/employee` | One state per day by legacy's precedence, with the check-in id, the correction, the refusal and the excuse; out of reach is 403 | `Attendance/AttendanceEmployeeGridTest` (7) |
| `GET /api/attendance/absent-today` | Expected, not checked in, not on leave; paginated | `Attendance/AttendanceAbsentTodayTest` (7) |
| `AttendancePopulation` | Who a report is about: everyone in reach, or those expected to attend (Q7 — active, with an active account), with the person filters the records list now shares | via all of the above |
| `ApprovedLeave::spans()` + `LeaveSpan` | The leave the reports read, through attendance's own contract; the slice-1 check-in guard's fake now uses the same shared fake (`FakesApprovedLeave`) | via the reports |

**790 tests passing, Pint clean, 60 routes.** The report scope, absent-today's
leave exclusion, and the "a refused day already explained is not a refusal"
rule were each verified to fail their tests when disabled.

**Who has a monthly row (Q7, as built):** active employees with an active
account. Legacy used its `attendance_check` flag; with the flag gone, the
account is what makes someone expected. A new employee hired mid-range is
expected for the whole range, as in legacy.

**Different from legacy, by the house standard:** day states are ints with
labels, and `checked_out` / `present` (one state, two legacy names) are one;
times are ISO 8601 with the offset; no selfie URLs — `*_has_selfie` and the
record ids for §13.2. **The three reports are not paginated** — they are
computed objects whose totals cover every row, as legacy's — which C27 would
otherwise require; recorded in API_DOCUMENTATION §14.

**Not ported:** the XLSX exports (a dashboard feature, later, as §4.5 said);
legacy's `/approved-leave-users`, which belongs to the Leave module.

**Next: slice 3** — the scheduled commands.

### 2026-10-16 — §4.5 attendance, slice 3 built: the schedules — §4.5 complete

Committed before it: slice 2b (`f813459`).

| Piece | What | Tests |
|---|---|---|
| `attendance:checkout-reminder` | Legacy's: 17:00 on working days, everyone still checked in (a refused check-in does not count), active accounts only; `--date` | `Attendance/AttendanceScheduleCommandsTest` |
| `attendance:auto-close` | Legacy's: 23:59 (Q10) on working days, open check-ins flagged missing, nothing invented, refused days untouched, idempotent; `--date` | same |
| `attendance:purge-selfies` | New (Q11): files older than three months deleted, `selfie_purged_at` set, the record kept | same |
| `NotificationService::sendToUsers()` | A fourth fan-out entry point: one bulk insert and one push job for an audience a module resolved | via the reminder |

11 tests; **801 passing, Pint clean.** The day close's refused-day exclusion
and the purge's start-of-day cutoff were each verified to fail their tests
when disabled. Legacy's `attendance:cleanup` is not ported, and nothing in the
ERP's schedule deletes an attendance record.

⚠️ **For the server, before the pilot:** the ERP now needs the scheduler —
`php artisan schedule:run` every minute (cron) — as well as the `queue:work`
process §4.3 already needed for push. Neither has run on the ERP server
before. Without the scheduler there is no reminder, no day close and no
purge, and nothing reports that they are missing.

**One question for the project owner** (with slice 2a's): closing the day
notifies nobody, as legacy, though the mapping planned it
([`ATTENDANCE_BUILD.md`](ATTENDANCE_BUILD.md) §4).

**§4.5 attendance is complete.** Next in dependency order: **§4.6, the
approvals engine** — a written design, reviewed before any code.

### 2026-10-16 — §4.6 approvals engine: the design, for review

Committed before it: attendance slice 3 (`8dec138`) — §4.5 is complete.

[`APPROVALS_ENGINE_DESIGN.md`](APPROVALS_ENGINE_DESIGN.md) is written and
waits for review; **no engine code until it is agreed.** It sets legacy's two
approval implementations side by side (leave: sequential, a rejection ends it;
documents: sequential or parallel, a manager's rejection advisory, the chief
decisive), and designs one engine that runs both — a `rejection_policy` per
approval, `step_order` for sequence and parallel, approvers resolved at
submission with Q2's skip rules, a final-approval guard and a completion hook
on the subject, legacy's reassignment, and the inbox and live request screen
both clients use.

**Seven questions for the project owner** are in its §9 — withdrawing a pending
request (legacy has none), a step that resolves to nobody, a chart change while
pending, who reassigns, who reads a chain, a note on a decision, and who a step
may be reassigned to.

### 2026-10-16 — §4.6 approvals engine: the seven questions, answered

The project owner answered all seven questions of
[`APPROVALS_ENGINE_DESIGN.md` §9](APPROVALS_ENGINE_DESIGN.md), each with the
recommended option; the design is **agreed** and amended where an answer
settled it.

| Q | Answer |
|---|---|
| 1 | **B** — the requester may **withdraw** a pending request while no step has been decided; it becomes cancelled |
| 2 | **A** — a step that resolves to nobody **refuses the submission**, naming the missing post |
| 3 | **A** — approvers are **frozen at submission**; a chart change is handled by reassignment |
| 4 | **A** — reassigning is the row-scoped **`approvals.reassign`**, granted to HR company-wide at first |
| 5 | **A** — besides the requester and the chain, holders of row-scoped **`approvals.view`** read a chain |
| 6 | **A** — a **note is optional** on approve and on reject, for every consumer |
| 7 | **A** — a step may be reassigned to **any active employee with an active account**, not the requester, not already on the chain |
| 8 | **A** — *asked while building:* a step resolving to a person **with no active account** refuses the submission, as Q2 |

**Where the engine deliberately differs from legacy** — added to the list in
"the decision round, answered":

10. A pending request can be withdrawn before any decision (Q1).
11. Reassignment is a scoped grant, not admin-only (Q4), and its target is any
    active account, not a manager or chief role (Q7).
12. Leave decisions may carry a note (Q6).

**Next:** engine step 1 of the design's §8 — tables, enums, models, `submit` /
`act` / `withdraw` / `reassign`, `pendingFor`, the resolvers and the skip rules,
tested against a fake subject.

### 2026-10-16 — §4.6 approvals engine, step 1 built: the engine

Not committed; on top of `8dec138`.

**Built** in `app/Modules/Approvals/` ([`APPROVALS_ENGINE_DESIGN.md`](APPROVALS_ENGINE_DESIGN.md)
§10), against a fake subject, no routes yet: the three tables, the enums and
models, `ApprovalService` (`submit`, `act`, `withdraw`, `reassign`),
`ApproverResolver`, `ApprovalInbox`. Legacy's leave rules (sequential, a
rejection ends it, the final-approval guard, reassignment and its log) and
document rules (parallel managers, an advisory rejection, a decisive chief)
are each a test, as are the eight answers above. `approvals.view` is seeded,
company-only until step 2; `approval.step_assigned` joins the notification
catalogue.

**52 engine tests; 853 passing, Pint clean, 60 routes (none added).** Seven
rules — the same-approver skip, the final-approval guard, Q8's account check,
withdrawal after a decision, the `ends` policy, Q7's eligible assignee and the
inbox's current-order filter — were each verified to fail their tests when
disabled.

**Settled while building** (design §10, none a workflow change): the
completion hook runs inside the engine's transaction, so the subject's status
and the approval commit together; the approver's notification text comes from
the subject per moment; "the step before it" looks past a stage skipped
entirely; an advisory route ends with exactly one decisive step.

**Open for November, with Documents:** what happens when an advisory route's
decisive step is skipped (the chief filing a document themselves).

**Next: step 2** — the endpoints of the design's §7, then leave (§4.7).

### 2026-10-18 — §4.6 approvals engine, step 2 built: the endpoints

Committed before it: engine step 1 (`dddf970`). This step is not committed.

**Built** ([`APPROVALS_ENGINE_DESIGN.md`](APPROVALS_ENGINE_DESIGN.md) §10, step 2;
[`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) §15): the approver's inbox
`GET /api/me/approvals` (`?status=decided` for what they decided), the live
request screen `GET /api/approvals/{approval}`, approve and reject with an
optional note, reassign, and withdraw. `ApprovalPolicy` scopes them: the
requester, anyone holding a step, or `approvals.view` within reach of the
requester's current unit; reassigning is `approvals.reassign`, seeded now. Both
are row-scoped in `PermissionReach`.

**Decided by the project owner:** an inbox row carries the request's own
summary («إجازة سنوية» · «3 أيام · …»), as legacy's queue did — `Approvable`
gains `approvalSummary()`, eager-loaded per subject type, so a page of the
inbox costs the same queries at any length.

**41 endpoint tests; 894 passing, Pint clean, 66 routes (six added).** Each
route guard and rule — the scoped step binding, `can:view` on every verb,
`permission:` and reach on reassign, who is a party, the summaries' eager
load, the four `can_*` flags, the departed-target and status validation —
was verified to fail its tests when disabled.

**For the dashboard's reassign screen:** its employee picker reads
`GET /api/hr/employees`, so HR needs `hr.employees.view` beside
`approvals.reassign`.

**Next:** §4.7, leave on the engine — the design's step 3.

### 2026-10-18 — §4.7 leave: the design, agreed, and slice 1 built

Committed before it: approvals engine step 2 (`2680679`). This slice is not
committed.

[`LEAVE_BUILD.md`](LEAVE_BUILD.md) — the leave build design, legacy's rules on
the engine — is **agreed**, with three answers by the project owner:

| | Answer |
|---|---|
| Attachments on a request | Up to **5** files, PDF / JPG / PNG, 10 MB each; **required for sick leave**, optional on other types |
| Attachments on an HR excuse | **Optional** for HR |
| A receipt to the requester on filing | **None, as legacy**; `leave.submitted` stays catalogued and unsent |

Its implementation plan is
[`superpowers/plans/2026-10-18-leave.md`](superpowers/plans/2026-10-18-leave.md):
twelve tasks in three slices.

**Slice 1 built** (`LEAVE_BUILD.md` §10): the type catalogue seeded with the
live nine and its CRUD; `leave_requests` and `leave_balances`; the balance
calculator; the employee's own balance and HR's balances list and update —
where each person's opening adjustment is entered (Q6). Six permissions.

**38 tests; 932 passing, Pint clean, 73 routes (seven added).** Every guard —
the retired-types gate, the form filters, each write's permission, the code
rule, the in-use deactivation, the calculator's approved / deducting / year /
floor rules, the scope on the list and the update, the floor below used days
— was verified to fail its tests when disabled.

**Next:** slice 2 — requests on the engine, with attachments.

### 2026-10-18 — §4.7 leave, slice 2 built: requests on the engine

Committed before it: slice 1 (`f756b73`). This slice is not committed.

**Built** ([`LEAVE_BUILD.md`](LEAVE_BUILD.md) §10;
[`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) §16.3–16.4): the shared
`attachments` table on the private disk; a leave request as the engine's
subject on the resolved chain (direct manager → مدير الموارد), with legacy's
balance re-check at the final approval and legacy's words in every
notification; filing with up to five files (a sick leave's report required);
the employee's list and withdrawal; the request read and its files for the
employee, the chain and `leave.requests.view` in reach. Attendance now sees
real leave — the check-in guard and every report.

**63 tests; 995 passing, Pint clean, 78 routes (five added).** Every rule —
the type's availability, reason and report, the file limits, working days,
the balance, overlap, files removed after a refused chain, the snapshot, the
re-check at the final approval, the hook's statuses and notifications, the
policy's three readers and its reach, the scoped file binding, the list's
filters, withdrawal of one's own only, and the attendance binding — was
verified to fail its tests when disabled.

**Next:** slice 3 — HR's excuses, return to work, the register.

### 2026-10-19 — §4.7 leave, slice 3 built: HR's side — §4.7 complete

Committed before it: slice 2 (`64c1189`). This slice is not committed.

**Built** ([`LEAVE_BUILD.md`](LEAVE_BUILD.md) §10;
[`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) §16.5–16.8): HR's excuses —
filed approved at once, refused on a day the employee attended, past the
balance only with `force`, undone with the row kept and the employee told;
return to work — the leave cut back to the day before or cancelled on its
first day, the unused days returned, the approval untouched; and the leave
register — every leave in reach over a window, clipped, with a summary over
the whole set. Three permissions; `leave.returned_to_work` joins the
notification catalogue.

**61 tests; 1056 passing, Pint clean, 82 routes (four added).** Every guard of
the slice was verified to fail its tests when disabled. A fresh review of all
three slices found nothing critical; its two important findings — the final
approval's balance re-check now takes the employee's lock, as legacy's did,
and a bare `year` on the register is that year — were fixed test-first, with
the register's dates now required in full (`LEAVE_BUILD.md` §10).

**§4.7 is complete.** Next in dependency order: **§4.8, the `/api/me`
surface** — profile, summary and the rest of the self-service contract.


### 2026-10-19 — §4.8 the `/api/me` surface built

Committed before it: leave slice 3 (`4a1a692`). This is not committed.

**The owner's answers, asked before any code** (legacy has no profile, photo
or home screen — its `/me` is the user row — so there was nothing to port):

| | Answer |
|---|---|
| **D10** — does v1 show the employee their pay block? | **B: shown from day one** — the whole block (decision 17), no switch |
| The employee's own national id on the self path | **Shown to its owner**; `viewIdentity` stays the gate for anyone else's |
| The photo | **JPG / PNG up to 5 MB**, private disk; a new upload **replaces** the old one; **no HR approval** |
| Today's card before anything is recorded | **`status: null`** («لم يُسجَّل بعد»), not absent — the day is not over and check-in is open all day (Q9) |

**Built** ([`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) §17), all in
`app/Modules/Me`, self-scoped, no `permission:` middleware:

- **The gate conflict (requirements §6.1), solved without a grant.**
  `EmployeeResource::forSelf()` opens the pay block and the national id for
  ONE row — the one whose id is the caller's own `employee_id`. Only `/api/me`
  calls it; `/api/hr/employees/*` stays decided by the permissions alone, for
  the caller's own row too.
- **`GET /api/me/profile`** — that rendering of the caller's employee, plus
  `photo` (`{uploaded_at}` or `null`).
- **`POST` / `GET /api/me/photo`** — a `PersonalPhoto` row in
  `employee_documents` (the 2026-10-14 decision), the old one soft-deleted and
  its file removed; streamed, never a URL.
- **`GET /api/me/summary`** — the home screen: `employee`,
  `attendance_today`, `attendance_month`, `leave_balance`, `notifications`,
  `approvals`, `leave_requests`, and `salary: null` until Stage 4. Attendance
  is read through the day grid, whose scope check moved into `grid()` so the
  self path reuses `days()` for the caller alone. A today with nothing
  recorded yet is left out of the month's expected **and** absent days, so
  the two cards agree.

**30 tests; 1086 passing, Pint clean, 86 routes (four added).** Every guard —
the self flag, the row-identity check and the self rule itself; the photo's
type and size rules, the replacement, the old-file removal, the new-file
cleanup on a failed write, the employee and type filters; the summary's
today rule and both month adjustments, the pending-requests filters, and the
grid's moved scope check — was verified to fail its tests when disabled.

⚠️ **What D10 = B moves onto the import (§4.9):** every axis is now
employee-visible the day the app ships, so HR's review rounds must check each
person's pay block before Batch 4 (requirements §6.1). §7's risk row says so.

**Next in dependency order: §4.9, the real import.**

### 2026-10-20 — the parity audit, and the owner's answers

[`PARITY_AUDIT_ATTENDANCE_LEAVE.md`](PARITY_AUDIT_ATTENDANCE_LEAVE.md) checked
attendance and leave against legacy rule by rule (103 rules). The
calculations matched; ten undocumented differences (C-1…C-10) and six legacy
defects the port had carried over (S-1…S-6) were put to the project owner.
**Answered by the project owner** (2026-10-20), and built (not committed):

| Item | Answer | Built as |
|---|---|---|
| C-1 المدير العام's own leave was refused (no manager above) | Skip step 1 | The head of the tree — the manager of a root unit — resolves the direct-manager step to themselves; the engine records it `skipped` with the new `SkipReason::TopOfTree` (5, «لا يوجد مدير أعلى من مقدِّم الطلب»), and مدير الموارد decides alone. A vacant root post is still refused |
| C-2 no seeded role reproduces legacy's default powers | Solved later by the owner; a section manager sees **only their unit's** employees (the ERP's reach, not legacy's whole department) | Nothing built; a grant plan before the pilot |
| C-3 inactive employees | An employee who is not on duty — **suspended or terminated** — takes no action and has none taken on them; their data stays readable. A suspended employee **cannot sign in** | `Employee::isOnDuty()`; `LeaveException` / `AttendanceException::unlessOnDuty()` refuse filing and withdrawing leave, HR's excuse and its undo, return to work, a balance change, a check-out correction, a refusal and its undo (422 «لا يمكن تنفيذ هذا الإجراء: الموظف ليس على رأس عمله.»). Login and refresh refuse a suspended employee's account (403 «لا يمكن تسجيل الدخول: الموظف موقوف عن العمل.»); suspending ends their sessions; the account stays enabled, so it works again once they are back on duty |
| C-4 the approvals inbox had no filters, and HR no list of all approvals | Implement the filters; HR gets a menu of every request | `GET /api/me/approvals` takes legacy's queue filters — requester name or staff number, unit (with subtree), subject type, filing day, and each subject's own (`FiltersApprovals`: leave type, leave dates) — and a sort. New `GET /api/approvals` (`approvals.view`, scoped by the requester's current unit): every approval, every status by default, with whose turn it is |
| C-5 withdrawal notifies nobody | Keep; the approver who opens it sees it was withdrawn | A withdrawn request now carries `cancelled_at` / `cancelled_by` (the requester); the approval reads «مسحوب», the step «أُغلقت بسحب الطلب» |
| C-6 `type` is `1`/`2`, not `check_in`/`check_out` | Explained (house standard C26); kept | Wording corrected here (§4.5) and in the mapping §10 |
| C-7 the register refuses an invalid month (legacy fell back to this month) | Kept as the ERP does | — |
| C-8 departed employees on the daily board and their grid | Not counted; the grid not reachable | The daily board counts only employees on the roll (not soft-deleted, not terminated); the employee grid of a departed one is 404 |
| C-9 notifications skip inactive accounts | A right change | — |
| C-10 the default allocation's env key was renamed | Noted | Check legacy's production `ANNUAL_LEAVE_DAYS` before cutover |
| X2 legacy's `/approved-leave-users` | Provide it | `GET /api/leave/on-leave?date=` (`attendance.records.view`): approved requests and excuses covering the day, filtered and paginated |
| S-1 future days counted absent | Count the days so far | New day state `9` «لم يُسجَّل بعد»: after today, or today with nothing yet. The monthly report and the grid count up to today (`counted_to`), so expected is per row; `/api/me/summary` now reads the grid as is |
| S-2 a late check-out left «انصراف مفقود» on the day | Clear it | A check-out landing on a flagged day clears the flag; the monthly count also ignores a flagged day that has a check-out |
| S-3 a corrected check-out could land on another day | Bound it | The corrected time must be on the check-in's day and not in the future |
| S-4 the second return to work over-stated the days returned | Report this act's days only | `days_returned` = the days this act handed back |
| S-5 an excuse could be filed for future days | Refuse past today | «لا يمكن تسجيل عذر لأيام لم تأتِ بعد.» |
| S-6 a future `recorded_at` was accepted | Refuse beyond a tolerance | More than 10 minutes ahead of the server is refused (`attendance.max_clock_ahead_minutes`); no age limit on old offline entries |

**Where the ERP now deliberately differs from legacy** — added to the list in
"the decision round, answered" and the engine's:

13. المدير العام's own leave is approved by مدير الموارد alone (C-1).
14. A suspended employee cannot sign in, and nobody acts on a suspended or
    terminated employee's attendance or leave (C-3).
15. Future days, and today before anything is recorded, are not absent (S-1);
    a late check-out clears the missing flag (S-2); a correction stays on its
    day (S-3); excuses stop at today (S-5); a recorded moment may not run
    more than 10 minutes ahead (S-6).
16. Departed employees are left off the daily board and their grid is 404
    (C-8), as legacy's deleted users were.

**1130 tests passing, Pint clean, 88 API routes (two added).** Each change
has its tests (`InactiveEmployeeTest`, `ApprovalListFiltersTest`,
`OnLeaveRosterTest`, and cases added to the attendance, approvals and leave
suites).

**For the dashboard:** the new day state `9` (grid and monthly), `counted_to`,
per-row `expected_days`, the two new screens (every approval; on leave today),
the inbox filters, and the new 403/422 messages.

### 2026-10-22 — the employee import by upload, backend built

[`EMPLOYEE_IMPORT_UPLOAD_DESIGN.md`](EMPLOYEE_IMPORT_UPLOAD_DESIGN.md), agreed
with the project owner the same day, and its plan
`docs/superpowers/plans/2026-10-22-employee-import-upload.md`, Tasks 1–10.
Not committed. The dashboard screen (Tasks 11–12, `erp-dashboard`) is next.

**Decided** (design §2): HR and the developer use it; **the workbook stays the
source** — an upload overwrites ERP edits to imported fields, and the dry run
shows each one first; leavers are **reported, never terminated** by the
import; the temporary passwords travel **in the real run's response only**;
one upload, dry run then real run on the same files, within **an hour**.
**R1** (asked while planning): a **terminated or suspended** employee still in
the workbook is **left untouched** and reported (`skipped`, a warning) — the
mapper writes every row as نشط, so an update would have put them back on duty
without the account their termination disabled.

**Built** (API_DOCUMENTATION §18):

- **A defect fixed in the importer itself** (design §7): with no صرح record for
  a person, an update wrote `null` over their stored national ID and mother's
  name — a re-run of `hr:import-employees` without `--sarh` would have cleared
  everyone's. The صرح-only fields are now left out of an update when the
  record is missing; a record with the field blank still clears it.
- The report (the command's xlsx and the screen's JSON) gains **التغييرات** —
  every field an update changes, old → new, as display text — and **غير
  موجودين في الملف** — everyone on the roll the file did not match, marked
  مستورد سابقاً / مُضاف يدوياً.
- The workbook reader's refusals are **Arabic and path-free**; the command
  prefixes the file it was reading, the screen «ملف الموارد» / «ملف صرح».
- `employee_import_runs`, `hr.employees.import` «استيراد الموظفين من ملف»
  (company-only, in no seeded role), `EmployeeImportRunPolicy` (viewSalary and
  viewIdentity company-wide too, decision 13), four endpoints under
  `/api/hr/employee-imports`, one import at a time (409), a run its uploader's
  alone (404), `hr:expire-import-runs` hourly, two audit events in a new `hr`
  group.

**Measured:** a dry run of the October files through the service on the
development database — **1.39 s**, 185 rows (184 `updated`: that database
already holds them; 1 skipped), 23 people on its roll not in the file. Its
files were deleted and the run expired afterwards. The development database
has `employee_import_runs` and the new permission.

**Then the dashboard screen** (`erp-dashboard`, `hr/employees/import`), checked
in the browser against the development API. The check found the upload sent
`FormData` under the axios instance's JSON content type — the file never
arrived; fixed as the leave forms do it.

**Final review** (a fresh reviewer over both repositories) — no critical
issue; three important ones, fixed with a failing test first:

- A row failing on the server put the exception's message — SQL, schema,
  bound values, a class name — into the report the API returns (C12). Now
  «تعذّر استيراد السطر بسبب خطأ في الخادم.», the detail in the log.
- **Time:** on an empty database the real run of the October files takes
  **33.79 s** (bcrypt per new account); the dry run 1.54 s. The dry run now
  hashes once; check and real run lift PHP's limit to 600 s, the lock to
  900 s. ⚠️ A reverse proxy in front of the API must allow ~2 minutes.
- A checked run could still be executed after a newer import had run,
  reapplying an older workbook; executing a run now retires every other
  checked one.

Ten minor points are deferred, listed in the plan's ledger.

**1177 tests passing, Pint clean, 92 API routes (four added); dashboard 289
tests.** Every guard was mutated and seen to fail its test.

### 2026-10-23 — the upload import: excluding rows, backend built

[`EMPLOYEE_IMPORT_UPLOAD_DESIGN.md`](EMPLOYEE_IMPORT_UPLOAD_DESIGN.md) §12,
agreed with the project owner the same day; plan Part 2, Tasks 13–16. Not
committed.

**Decided:** HR may **leave rows out** of an import on the review screen —
not edit them, so the workbook stays the source (U7); for **this upload only**
(U8); and the dry run is **re-checked** with them left out, so the real run
still imports exactly what was reviewed (U9).

**Built** (API_DOCUMENTATION §18.5): `PUT /api/hr/employee-imports/{run}/exclusions`
(the whole list each time, under the import lock); the importer's outcome
`excluded` «مستبعد» — nothing written, the person still counted as present in
the file, and the row out of the national-ID and Sham Cash checks;
`importable_rows` and `excluded_rows` on the run (a new migration, applied to
the development database); the real run reads the saved list; the audit event
`employees_import_excluded`, and the excluded rows on `…_executed`.

**Then the screen** (Tasks 17–18): a checkbox per importable row in السطور,
«تطبيق الاستبعاد», «تراجع», and «استيراد فعلي» disabled while the ticks differ
from the saved list — checked in the browser on the development API with the
October files (no real import there).

**Found during that check and fixed (a Part 1 defect):** a workbook refused for
missing columns stayed **locked on Windows** — openspout closes a sheet only at
its end — so the upload's cleanup could not delete the stored copy, and nothing
would ever expire it. The reader now reads the sheet to its end before
refusing. Two orphaned copies from refused uploads on 2026-10-23 02:43 remain
in `storage/app/private/hr-import/runs/` on the development machine.

**Final review:** no critical or important finding; seven minor ones — then,
at the project owner's request (2026-10-23/24), six of them fixed test-first:
the checkboxes are disabled while a re-check runs; the list is capped at 5000
rows; the real run may carry the list the screen showed and refuses another
(«تغيّرت قائمة المستبعدين…»); any failure while reading a sheet releases the
file, and a corrupt sheet is an Arabic refusal, not a server error; the hourly
sweep runs under the import lock and skips an hour while an import runs; and
which rows may be excluded is judged on a fresh dry run at each re-check. The
seventh was wording in the spec. The ten minors of the first review stay
deferred (plan ledger).

**And the first review's ten minors** (2026-10-24, at the project owner's
request, test-first): two were already done (the sweep's lock; the unused test
property). The rest: the sweep runs every five minutes; the real run checks
the stored files' hashes; both uploads are stored inside the cleanup, and the
report and passwords files are built in the private `hr-import/tmp` folder;
the run carries `seconds_left` and the screen counts down from the server's
clock; Arabic counts agree («دقيقتين»، «5 دقائق»، «3 موظفين»); the screen
follows the address (Back or the menu link returns to choosing files), asks
before leaving a run whose passwords file is still in memory, and says why a
run in the address cannot be found; the shared confirmation dialog renders its
title as plain text; one helper saves a file for both downloads.

**1212 tests passing, Pint clean, 93 API routes (one added); dashboard 309
tests.**

### 2026-10-24 — the Kobo id is the employee number

**The number a person signs in with is their Kobo id** (project owner,
2026-10-24; [`KOBO_EMPLOYEE_NUMBER_DESIGN.md`](KOBO_EMPLOYEE_NUMBER_DESIGN.md)).
The `EMP-00001` generator is gone. K1: every employee has one — required when
HR adds someone by hand, and an import row without one stays skipped. K2: it
never changes — the model refuses a new number on any write, beneath every
writer; a wrong one means deleting the employee and adding them again, and
deleting frees the number (`<number>-deleted-<id>`; a restore takes it back if
still free). K3: the
import still matches people through `employee_import_sources` (`kobo:<id>`)
and writes the same id into `employee_number` when it creates someone; an
employee already holding that number is adopted only when live, unknown to the
import and under the row's name (compared folded) — otherwise the row is
refused, never merged (project owner, after the final review).

Digits only, no leading zero, at most 20 (`582974643`) — one pattern for the
API, the model and the import, which refuses an ID_Sarah cell that is not
already one clean number rather than stripping it into one. Rows numbered before
the rule stay editable; `php artisan hr:renumber-from-kobo` (`--dry-run` first)
moves imported people onto their Kobo id and ends their sessions, since their
login changed; it names everyone it skips or the model refuses, and its dry
run makes the same writes and rolls them back. The dev dry run reads «Renumbered
185, already numbered 0, skipped 0, refused 0, deleted 0»; deleted people are
left alone; the real run waits for the
project owner.

Assumed at review: no real employee is on a production server yet, so nobody
loses an `EMP-…` login they use; the development seeders invent Kobo ids
(`9` + eight digits) for their test staff.

The dashboard asks for «رقم كوبو (الرقم الوظيفي)» on create, shows it
read-only on edit and never sends it there; the sign-in placeholder reads
`582974643 / name@example.com`.

**1243 tests passing, Pint clean, no route added; dashboard 313 tests.**

### 2026-10-24 — an employee added by hand gets their account

**`POST /api/hr/employees` creates the account too** (project owner, 2026-10-24;
[`EMPLOYEE_ACCOUNT_ON_CREATE_DESIGN.md`](EMPLOYEE_ACCOUNT_ON_CREATE_DESIGN.md)).
The import already gave every person it created an account; adding someone by
hand did not, against «كل موظف له حساب دخول». Now the employee and the account
are made in one transaction — no email, no role, `must_change_password` — and
the `201` carries `account: {user_id, login, temporary_password}` beside
`data`, the only time the password is ever shown. The dashboard shows it once,
with copy buttons, until «تم». One generator for both paths
(`TemporaryPassword`). Decided at review (project owner): someone created as
منتهي الخدمة gets a disabled account and no password; someone created as موقوف
gets an enabled account and a password (sign-in is refused while suspended);
the message is «تم إنشاء الموظف وحساب دخوله.».

**1248 tests passing, Pint clean, no route added; dashboard 316 tests.**

### 2026-10-24 — the import reads one file

**HR merges the صرح columns into their own file** (project owner, 2026-10-24),
and the import no longer reads or accepts the صرح export. The seven columns it
took from صرح — the three name parts, mother's name, national ID, sons and
daughters — are now **required** columns of `قاعدة البيانات`, **under their صرح
headers**, so HR copies them across as they are (`WORKBOOK_COLUMN_MAP.md`). A
blank one never erases what an earlier run stored; a blank first name falls
back to splitting the full name, reported. The birth date is `مواليد_دقيقة`. The
upload API refuses `sarh` with «ملف صرح لم يعد مستخدماً — ادمج بياناته في ملف
الموارد البشرية.», the screen takes one file, `hr:import-employees` has no
`--sarh`, and the runs table drops its `sarh_*` columns (no run still held a صرح
file when it ran on the development database).

**1249 tests passing, Pint clean.**

### 2026-10-26 — my days, and the app gets its own repository

Committed that day: the import, Kobo and account work of 2026-10-22 to 2026-10-24
as `f1e72ae`, and `779b497`, which restored §17.4 and §18 of
`API_DOCUMENTATION.md` after a merge lost them.

**`GET /api/me/attendance/days`** (`8b689f1`, API_DOCUMENTATION §17.4) is the month
calendar of the app's slice 3. It serves §14.3's day grid for the caller's own
employee through the same `days()` as HR's grid and `/api/me/summary`, so the
day-state precedence is decided in one place. A `from`/`to` window or a `month`,
at most 92 days; an `employee_id` sent is ignored; no employee is a 403.

**The app's design and first plan** (`742b43c`, `2387ae8`:
`docs/superpowers/specs/2026-10-25-erp-employee-app-design.md` and its plan for
slices 0–1). What §1 planned as re-pointing `../doc_approval` became a copy of its
`v11_employee_app` branch in a new repository with history kept,
`../alraqi-erp-app`, named «موظف الراقي». Built foundation first, then one slice
per area, 0 to 8.

⚙️ **D8 and D11 are taken there:** the legacy Firebase project is reused (the
design's A5), and the application id is `tech.alraqi_company.erp` (A3).

**94 API routes (one added).**

### 2026-10-31 — attendance work sites and location review, built

`c9018bf`, `1927a0d` and `73117a1` on 2026-10-31, `34367b4` on 2026-11-01. Only the
last has a message body, and no design document, decision round or earlier entry
here covers this work, so **who asked for it and why is not recorded.** What
follows is read from the commits.

- **Work sites** (`c9018bf`): `work_sites`, `work_site_versions` (effective-dated
  geometry) and `employee_work_site_assignments`. Seven routes under
  `/api/attendance`, and `attendance.work_sites.{view,manage}`, company-only.
- **Classification** (`1927a0d`): `attendance_location_reviews`, an immutable
  snapshot of site and measurement per event, resolved at `recorded_at`. Off by
  default (`ATTENDANCE_LOCATION_REVIEW_ENABLED`). The app could send
  `location_accuracy_m`, `location_fix_at` and `location_is_mocked`. Only `inside`
  started `in_process`; every other reason started `for_review`. GPS quality never
  refused an event, and a review status never changed a report's counts.
- **The manager's decision** (`73117a1`): `attendance.records.approveLocation`,
  row-scoped; approve one record, or in bulk (up to 100 ids, or up to 200 by
  filter); two routes, and queue filters on the records list.
- **A defect fixed** (`34367b4`): bulk approval by filter ignored the status filter
  it was sent, so a manager viewing `for_review` rows could approve rows that were
  not on their screen. Any status but `in_process` became a 422.

Clients: dashboard `3bdb4f9`, `85d178e`, `fa9dd8b`; app `a610dfa`, `8217cac`.

**103 API routes (nine added), 49 permissions (three added), four tables.**

### 2026-11-02 — work sites and location review removed

`cdaaa51` at 11:59, in the same minute as dashboard `f20ea95` and app `4b5c9ad`;
then `dc03eae` at 12:05.

**Gone:** the nine routes, the three permissions, the four tables, the GPS-quality
request fields, `location_review` on every response, the `location_review` config,
the API document's sections and the Postman entries, and the three test files.
Checked 2026-11-04: in `app`, `config`, `database`, `routes`, `tests` and `postman`
the feature's name now appears only in the removal migration and its test.

**What `2026_11_02_100000_remove_attendance_work_sites` does:**

- drops the four tables, deletes the three permission rows and flushes the
  permission cache;
- deletes `audit_logs` rows of the four feature models, and the `api_request` rows
  for the feature's paths. `dc03eae` added that second deletion and
  `WorkSiteRemovalMigrationTest`, which checks other attendance rows stay;
- restores nothing on rollback. Its `down()` holds one comment: «The owner
  requested permanent deletion of these feature records.»

`dc03eae` edited the migration in place, so a database migrated between the two
commits would have missed the `api_request` cleanup. The development database has
no such rows left.

**What survives:** the code, in git. `34367b4` is the last commit that carries it,
and the branch `codex/work-site-attendance` still points at `73117a1`. The app's
local database stays at version 2 with three
unused nullable GPS columns, because going back to 1 would crash installs that
already upgraded (`4fc2666`).

⚠️ **Why it was removed is not recorded. Questions for the project owner:**

1. **Why were work sites and location review removed, and is that final?** The
   messages of `cdaaa51` and `dc03eae` are empty, and the migration's comment says
   the owner asked for permanent deletion, not why. Today the only location
   evidence is the coordinates and selfie on the record, and the only decision is
   HR's refusal.
2. **Does the audit deletion stand as an exception?** `START_HERE.md` §5.7 calls
   `audit_logs` append-only and says the production database user should hold
   INSERT and SELECT only. This migration deletes rows from it, and would fail
   under such a user.

**94 API routes, 46 permissions.**

### 2026-11-02 — a refused day counts its refused check-ins

`837fc1e`. A day refused several times is one row on the daily board and one day
in the grid, keyed on its first refused check-in, so the later attempts showed only
in the records list. The rejection object now carries `refused_check_ins`: how many
check-ins that day were refused, that one included. The daily board, an employee's
days and `/api/me/attendance/days` share the object, so all three have it. No route
added.

Dashboard `c34b006` adds «عدد التسجيلات المرفوضة في هذا اليوم: N» when a day was
refused more than once; app `9676f59` re-copies its fixture.

### 2026-11-03 — the leave and approval examples are valid JSON

`9a3b736`, documentation only: the `…` placeholders in the API document's leave
request and approval examples are written out, because the app's contract tests
parse those examples as fixtures.

### 2026-11-04 — where this leaves the work order

§4.1–§4.8 are built. §4.9, the real import, has not run. §4.10: slices 0–4 are
merged to the app's `main` (`8eafbef`), the last of them leave; slice 5, approvals,
is next. §4.11, the pilot, is not released. `START_HERE.md` §10 lists what each
waits on.

**1267 tests passing (5575 assertions), Pint clean, 94 API routes, 46 permissions.**

### 2026-11-07 — leave details for the approver (app slice 5)

`885609c`. Two additions so an approver can decide a leave without asking HR, both
admitted by being on the chain, with no permission asked:

- **`details` on the inbox row** (`GET /api/me/approvals`, API §15.2): the leave's
  `start_date`, `end_date`, `requested_days` and the requester's `balance`
  (`year`, `remaining_days`, `after_request`). `null` for any subject but leave.
  `after_request` is not clamped: pending requests reserve nothing, so two can
  each fit and pass together, and a negative figure says so. The balance is
  `null` when the leave does not deduct and on `?status=decided`. The engine's
  side is `Approvable::approverRowDetails()` and `ApprovalRowDetails`.
- **`approver_view` on the leave read** (`GET /api/leave/requests/{id}`, API
  §16.4): the employee's current job title and department, and the same balance.
  Absent for anyone not holding a step on the chain, the requester and an HR
  reader off it included. Built in `LeaveApproverDetails`.

The same commit corrected `API_DOCUMENTATION.md` §1 on tokens (one access token
per session, not per user), the documentation item the app's design §9 listed as
owed by the ERP side. No route added.

### 2026-11-08 — one of my attendance records by id (app slice 6)

`d8cb85e`. **`GET /api/me/attendance/{record}`** (API §12.5): a notification about
a record carries only its id, and the app opens the day it is about from it.
Refused records included. Self-scoped: a colleague's record, an unknown id and an
account with no employee are the same 404. **95 API routes (one added).**

### 2026-11-09 — where this leaves the work order

§4.1–§4.8 are built. §4.9, the real import, has not run. §4.10: slices 5
approvals and 6 notifications were merged to the app's `main` on 2026-11-08
(`c5d9ea7`, `4c81c54`), and slice 7, حسابي and راتبي, on 2026-11-09 (`0598ccf`).
Slice 8, pilot hardening, is next: on-device checks and the release build. The
app holds the Android Firebase config for `tech.alraqi_company.erp`; the iOS one
is not there yet. §4.11, the pilot, is not released. `START_HERE.md` §10 lists
what each waits on.

**1289 tests passing (5667 assertions), Pint clean, 95 API routes, 46 permissions.**

### 2026-11-09 — work shifts: a plan, and a decision round opened

A plan for work shifts arrived: fixed, flexible, rotating, cyclic and dated
schedules, overnight shifts, and the guards' 3 × 24 h on, 3 days off. Not built.
It reopens three answers of 2026-10-16 — Q8 (no day off, no holidays), Q9 (no
"late") and Q10 (one close at 23:59) — and needs the attendance day to become the
shift rather than the calendar date: today a check-out must fall on its
check-in's date, so no overnight or 24-hour shift can be recorded.

[`DECISION_ROUND_WORK_SHIFTS.md`](DECISION_ROUND_WORK_SHIFTS.md) asks thirteen
questions (S1–S13), the first whether shifts come before the pilot or after it.
The D12 pilot group has no guards. The round carries legacy's evidence: the 20
guards' check-ins cluster just after midnight and their check-outs just before
it, and 41% of their check-ins end as missing check-outs against 20% company-wide.

**S1 answered the same day: A.** The app's release is delayed and shifts are
built first; §4.10's slice 8 comes after them, because shifts change the app's
check-in, home card, "my days" and offline queue. S2–S13 are open.

### 2026-11-09 — work shifts: the decision round, answered

All thirteen answered the day the round opened; the round is closed. Q8.1, Q9 and
Q10's reminder and close of 2026-10-16 are superseded; Q8.2 (no holiday calendar),
the 60-minute minimum between check-in and check-out, and no check-in during
approved leave stand.

| | Answer | What it changes |
|---|---|---|
| **S1** | Shifts before the app's release | Slice 8 waits for shifts |
| **S2** | Fixed day, fixed night, the guards' cycle | Rotating, flexible and dated hours are **not built** |
| **S3** | Default: **09:00–16:00, Saturday to Thursday** | Everyone without another schedule has **Friday off**, and a start time. Not today's rules, so switching it on changes the day for everyone: it is its own step, after the re-key |
| **S4** | Late and early recorded, no penalty; **15 minutes' grace** | Minutes beside the day's state, not new states; nothing deducted until payroll |
| **S5** | Per shift: reminder at the end, **close 4 hours after it** | 17:00 and 23:59 go: the default reminds at 16:00 and closes at 20:00 |
| **S6** | No holiday calendar yet | `isChargeableDay()` stays the hook |
| **S7** | **72 hours on, 3 days off**, every duty at **08:00** | A 6-day cycle with a start date per guard; nobody else works a cycle |
| **S8** | **One check-in and one check-out per 72-hour duty** | Split into three 24-hour shifts. A missing check-out leaves all three missing, with no hours |
| **S9** | Leave charges scheduled working days only; a 72-hour duty charges **3 days** | Leave reads each person's schedule; Fridays off and rest days are never charged |
| **S10** | A night shift belongs to its **start date**; check-in opens **60 minutes** early; a check-out counts up to **4 hours** late; a check-in outside every window is **accepted and flagged** | The matching rule |
| **S11** | Hours within the shift and outside it | Both derived from the two records; no overtime approval |
| **S12** | HR only, company-wide | New permissions are company-only, classified in `PermissionReach` |
| **S13** | One-off changes by HR, and swaps now: a guard requests one naming the other, **no acceptance by the other guard**, one step by the **direct manager** | Swaps are a new subject on the approvals engine, with a one-step chain; the other guard is told, not asked |

**Three things to settle while building, not by the owner:**

- **The guards' duty and S10's window.** Check-in opens at 07:00 and the duty's
  close falls at 12:00 on its fourth day (08:00 plus 4 hours). A guard's next duty
  is three days later, so windows never overlap.
- **A guard's 72 hours and today's day-based rules.** One check-in covering three
  shifts means the per-day rules — one check-in per day, the check-out on the same
  date — are replaced by per-shift ones, not loosened.
- **Friday check-ins** under the default are accepted and flagged (S10), so the
  daily board shows them as outside the schedule, not as a working day.

Order of the build: `START_HERE.md` §10, item 0.

### 2026-11-09 — work shifts, piece 1: the backend core, built

On branch `work-shifts-core` (from `phase_1` at `c43e616`), not merged. Spec
`docs/superpowers/specs/2026-11-09-work-shifts-backend-core-design.md`, plan
`docs/superpowers/plans/2026-11-09-work-shifts-backend-core.md`; built in six
steps, the first changing no behaviour.

- **Records belong to shifts.** `attendance_records.shift_date` (backfilled
  with `DATE(recorded_at)`), `outside_schedule`, `checkout_reminded_at`.
- **The Scheduling module:** shifts, weekly and cycle schedules, dated spans
  per person; `OFFICE` and `GUARD` seeded; 16 routes and two company-only
  permissions (API §19).
- **One resolver** (`ExpectedShifts`, implemented by Scheduling) and **one
  definition of a duty** — up to three back-to-back shifts.
- **The rules:** check-in opens 60 minutes before a duty and is for the first
  duty without one; outside every window it is accepted and flagged; a
  check-out closes the latest check-in whose duty has not closed (end + 4 h),
  judged on its tapped moment, so S-2 holds; HR's correction stays within the
  close (S-3 generalised).
- **One shift clock** every five minutes replaces the 17:00 reminder and the
  23:59 close.
- **One day engine** (`AttendanceDays`) for the daily board, the grid, the
  monthly report, absent-today and `/api/me`: a duty spread over its shifts,
  late and early beyond 15 minutes' grace, within and outside minutes.
- **Leave** charges each person's scheduled days.
- **`OFFICE` is the default** (09:00–16:00, Saturday to Thursday); the company
  calendar's working days, window, reminder and close are gone.

⚠️ **Contract change** for the dashboard and the app (API §14): `working_day`
and the grid's `working_days` are per person now; day rows carry `shift`,
`late_minutes`, `early_departure_minutes`, `minutes_within_shift`,
`minutes_outside_shift`, `outside_schedule`. Pieces 3 and 4 adopt them.

**Rulings** made while building are in the plan's ledger and the branch's final
report; the ones that change behaviour beyond the spec: deleting a future span
reopens the one it closed; an outside-schedule check-in is one per date; a
guard's missing check-out counts three missing shifts.

**After the final review's fixes (below): see the closing line.**

**The final whole-branch review** (a fresh reviewer, the same day) found two
critical and four important issues; all are fixed, each with a test that failed
first:

- **The default schedule was unprotected:** deleting or deactivating `OFFICE`
  made every attendance call fail, and re-drawing it re-read every unassigned
  person's past days. It is now fixed in place.
- **A schedule change cut a guard's duty short.** Assigning a new schedule from
  a date inside a duty that already has its check-in is now refused, naming
  the first allowed date — the day after the duty. (The build had changed the
  plan's expected behaviour without a ruling; the plan's intent is restored.)
- **An outside-schedule check-in after the shift showed the shift present.** It
  now counts as the shift's presence only where it overlaps the shift.
- **An ended span could be stretched back over past days.** Refused.
- **The shift clock and the leave register read schedules once per record**
  (about 1,500 queries every five minutes at 185 people). Batched.
- **A deploy without the seeder broke attendance.** A data migration seeds the
  schedules.
- **A check-out on the fifth date of a late-starting 72-hour duty was refused**
  (the look-back was a day short). Fixed.

Nine minor findings are deferred, listed in the branch's final report.

**1402 tests passing (6063 assertions), Pint clean, 111 API routes, 48 permissions.**


### 2026-11-10 — work shifts, piece 2: one-off changes and duty exchanges, built

On branch `work-shifts-changes` (from `work-shifts-core` at `b8ea30f`), not
merged. Spec `docs/superpowers/specs/2026-11-10-work-shifts-changes-and-swaps-design.md`,
plan `docs/superpowers/plans/2026-11-10-work-shifts-changes-and-swaps.md`. It
builds S13 (HR's one-off changes and guards' swaps, both now).

**Decided while designing (2026-11-10), by the owner:**

| | Decided |
|---|---|
| A swap | **Two duties exchanged**: A works B's, B works A's. A cover (nothing in return) is not built |
| Who | **Guards with the same direct manager**: both on a cycle schedule on the dates involved |
| A past day with a check-in | HR may change it; the check-ins it touches are **matched again** by the check-in rule. Refused if something recorded would have been refused |
| Undoing an approved swap | **HR cancels it** before the earlier of its duties opens; both are told |
| 144 hours in a row | **Allowed, as two duties**, each with its own check-in and check-out (S8) |
| Telling the employee of HR's change | For today or later; a past correction is silent |
| Storage | One table of per-date changes, written by HR and by approved swaps; the resolver reads it before any schedule |
| A run's length | At most **six** back-to-back shifts: the six-day look-back every reader uses places the cuts correctly up to six |

**What was built:**

- **`shift_changes`** — a person's shift on a date (or a day off), origin HR or
  swap; read first by the resolver, so the check-in rules, the shift clock, the
  reports, `/api/me` and leave counting follow it with no change of their own.
  The calendar's `source` gains `change` and `swap`.
- **HR's changes** — three routes under `/api/hr/employees/{employee}/shift-changes`:
  a range of up to 31 days, all or nothing; past days re-match the touched
  check-ins (outside-schedule flags, shift dates, the missing-check-out flag and
  the reminder follow the new shift); the employee is told for today or later.
- **`shift_swaps`** — a new subject on the approvals engine (alias `shift_swap`,
  one step: the direct manager). One check runs at filing and again before
  approval: someone else, still employed, both guards, the same manager (filing
  only), two duty starts, different, neither opened, no other live swap or
  change on its dates, no leave, no run over six. Approval writes both guards'
  rows; HR's cancellation deletes them.
- **Five routes for the guard** under `/api/me/shift-swaps` (options, list,
  file, show, withdraw) and **three for HR** under `/api/scheduling/swaps`
  (list, show, cancel). Eight notification types.
- **Leave** is read through a new contract, `BlockingLeave`, which Leave
  implements, so Scheduling does not import Leave's models.

**11 routes (122 in all), no new permission (48).** Deploy: `migrate`.

**The final whole-branch review** (a fresh reviewer, the same day) found no
critical issue and six important ones; all are fixed, five with a test that
failed first:

- **Removing an HR change or cancelling an exchange could leave a run longer
  than six shifts** — the limit every reader depends on. Both are now refused
  when they would.
- **Re-matching refused an unrelated HR change** after two back-to-back duties
  (the 144-hour case): the check-ins just before its window were not counted,
  and the duty it judged a check-out against was cut short. Fixed.
- **The leave rule read the days between the two duties**, so leave on a
  guard's own duty in between refused the exchange. It reads the duties' dates.
- **A partner who leaves before the duty he takes passed.** Refused.
- **Approval did not lock the two guards** before its re-check, as leave's
  does. It does now (a race SQLite cannot show, so no failing test).
- **The exchange lists ran about sixteen queries a row.** Batched.

Five minor findings are deferred, listed in the branch's final report.

**1479 tests passing (6336 assertions), Pint clean, 122 API routes, 48 permissions.**


### 2026-11-10 — work shifts, piece 3: the dashboard's screens, built

On branch `work-shifts-dashboard` in **both** repositories (backend off `main`
at `6493015`, the merge of pull request 8, which carries pieces 1 and 2; dashboard
off `phase_1`), **uncommitted**. Spec
`docs/superpowers/specs/2026-11-10-work-shifts-dashboard-design.md`, plan
`docs/superpowers/plans/2026-11-10-work-shifts-dashboard.md`. It builds the
dashboard side of S13: HR runs work shifts without a developer, and a guards'
manager decides an exchange in the dashboard.

**Decided while designing (2026-11-10), spec §1.1:**

| | Decided |
|---|---|
| D1 | Managers decide exchanges **in the dashboard too**: a general approval screen, `approvals/:id` |
| D2 | HR's day-to-day edits are made **from the calendar** (click a day; tick rows to assign a schedule); the employee profile also gets a «الجدول» tab |
| D3 | The attendance screens change only by the **shift, late and early-departure** columns and totals; not the outside-schedule flag, not minutes within/outside the shift, not new wording for statuses 7 and 9 |
| D4 | **Dashboard-only, no new backend detail for approvers**: the manager decides from the approval's `subject.summary`; no calendar library (a resource timeline is a paid plugin; the free ones handle RTL and per-employee paging poorly) |
| D5 | The calendar API listed leavers, filtered a unit without its subtree and had no search: **fixed in the backend first** |

**What was built:**

- **Backend** — `GET /api/scheduling/calendar` lists employed people only
  (نشط or موقوف), takes the reports' person filters (`employee_id(s)`,
  `department_id(s)` with the subtree, `search`), and an unknown unit or person
  now narrows to nobody (an empty page) instead of answering 422. One
  implementation: the filter moved from Attendance to a scope on `Employee`
  (`FiltersPeople` concern) which both modules read; the attendance reports
  behave exactly as before. **No migration, no new route, no new permission.**
- **Dashboard**, `src/sections/scheduling/`, a sidebar group «الورديات
  والجداول»: the **calendar** (people × dates, coloured by source, URL filters,
  click or shift-click to change a day or a range, bulk schedule assignment with
  a per-person result table); **shifts** and **schedules** (create, edit,
  delete; the editor lists a weekly schedule from Saturday while sending each
  row's own `position`); the profile's **«الجدول» tab** (schedule periods,
  one-off changes, «عرض في التقويم»); **HR's exchanges** (`scheduling/swaps`,
  filters, detail, «إلغاء التبديل»); the **general approval screen**
  (`approvals/:id`) reached from the inbox, with the inbox's `subject_type`
  filter and the notification routing for `shift_swap`; the **attendance
  columns** (shift, late, early departure, in the daily board, the monthly grid
  and the profile's days). The roles screen can now grant `scheduling.view` and
  `scheduling.manage`.

**Rulings taken during the build that change behaviour:**

- **Editing a schedule sends `days` only when they changed.** The API refuses
  any `days` on an assigned or default schedule, so always sending them made
  those schedules impossible to rename or deactivate. A failed load of the
  shifts list shows the error and blocks the save (otherwise every row would
  read «راحة»).
- **«إنهاء» shows on a schedule period that has started and not ended**
  (`from_date` today or earlier, `to_date` empty or today or later), as API
  §19.3 allows; a period not yet started offers only «حذف».
- **The approval screen's approve button reads «موافقة»**, like the leave
  screen's: one manager decides leave and exchanges, one word for one action.
- **No withdraw button** on the approval screen: withdrawing is the exchange's
  own route (`/api/me/shift-swaps/{swap}/cancel`, the guard's, in the app), not
  the engine's.
- The default calendar window, "today" and "past" are **Damascus** dates, not
  the browser's.

**Fixed after the final whole-branch review:** the shift-change modal no longer
opens on «يوم راحة» (a placeholder «اختر الوردية…» comes first, «يوم راحة» is
chosen on purpose, save stays disabled until a choice), and the profile tab's
«تعديل الوردية» takes a from/to range of up to 31 days; a bulk assignment to a
unit now covers its employed people only (a person who left is not assigned),
and the result table names every person.

**Deploy:** backend, no migration. After deploy an admin adds `scheduling.view`
and `scheduling.manage` to HR's role on the roles screen (no seeded role has
them; both are company-only).

**Verification (2026-11-10, the working tree as it stands):** backend
`php artisan test`: **1487 passed**, exit 0; `vendor/bin/pint --test` passes. Dashboard
`npm test`: 393 passed, 0 failed; `VITE_API_URL=https://example.test npm run
build` exits 0 (the config refuses a production build without the URL, by
design). `npm run lint` was **not** run repo-wide: it already fails on 82
untouched files (985 errors, mostly `react/prop-types`; the repository's
components use no PropTypes), so each task was gated on `npx eslint` over its
own files with that rule off. The six manual cases are `E2E-013`–`E2E-018` in
the dashboard's `docs/MANUAL_DASHBOARD_TEST_SCENARIOS.md`.

**The end-to-end walk in a browser (2026-11-10)**, against the local API at
phone width, as HR and as the guards' manager: shifts (create, the in-use
refusal), schedules (Saturday-first editor; `OFFICE` renamed — days no longer
sent), the calendar (search, colours, bulk assignment naming each person), the
profile tab (assign, the editable range, the past-date note, the 31-day cap), a
one-off change (save blocked until a shift is chosen), an exchange filed,
approved on `approvals/:id`, shown in blue for both guards, and cancelled by HR
with both schedules restored, the attendance columns, and dark theme — all
passed. It found six small defects, fixed and re-reviewed the same day: Arabic
day counts («6 أيام», not «6 يوماً»); the calendar's name and staff number
running together; the sticky name column too wide on a phone; the exchange
list's 72-hour duties shown as «08:00 – 08:00»; a manual-test line expecting
who cancelled an exchange; and, in piece 1's backend,
`EmployeeWorkScheduleResource` sending `created_by.name` from the account (always
null) instead of its employee's name — now `createdBy->employee?->full_name`,
eager-loaded, with a test.

**Deferred minors** (each task's review; none blocks):

- *Needs the owner's approval of wording* — Arabic the implementers chose:
  the calendar's legend «افتراضي / جدول / تعديل / تبديل», its window error,
  empty-grid line, «قسم #N» fallback and «تنتهي في اليوم التالي»; and the
  schedule delete confirmation text (the spec gave no sentence).
- *Duplication to extract* — the submit/422/dirty handling repeated in the shift
  and schedule modals (a shared hook before a third modal copies it);
  `fieldError`/`errorLine` copied across the scheduling modals; `STATUS_BADGE`
  duplicated in `ApprovalRequest.jsx` and `ApprovalsList.jsx`; the calendar
  screen is 425 lines (move its filter bar to `CalendarFilterBar.jsx`);
  `shiftEnd` in `Shifts.jsx` splits `shiftSpan`'s text on " – " (a
  `shiftEndText` helper would be sturdier).
- *Loading and error cues* — `useSchedulingOptions` does not pass through
  `loaded`/`incomplete`, fetches schedules the schedule modal never uses, and a
  failed schedules fetch blocks the schedule modal under a shifts message; the
  schedule modal's submit is silently disabled for an invalid cycle length;
  changing month on the profile tab keeps the old rows on screen; a 403/404 on
  `?swap=` shows an alert above the table rather than a `StatePanel`; the
  approval screen shows `status_label` twice; blank minutes cells sit beside "0"
  count cells in the monthly totals (as specified).
- *Robustness* — `ShiftChangeModal`'s reset effect depends on `loadChanges`, so
  a range change while open wipes the draft; its remove does not clear an
  earlier error; no stale-response guard on concurrent loads; the exchange link
  is a plain `<a href>` (a full reload; use the router `Link`); the `?swap`
  fetch effect would refetch in a loop on a body without a matching id; the
  `page` in the exchanges URL is not sanitised; a half-typed or inverted window
  warns but the list loads unfiltered; the next-day marker is shrunk twice in
  `<sup>`; `--default-border` has no dark override checked; ending a span also
  reloads the changes list needlessly; `asList`'s two-key fallback is
  speculative.
- *Missing tests* — a suspended employee stays on the calendar; the active
  filter in `useSchedulingOptions`; `toShiftChangeBody` with a null shift id;
  `swapWindowProblem`. Also: `Employee::scopeMatchingPeople`'s docblock should
  say the `*_ids` must already be arrays.
- *API gaps recorded, not worked around* (spec §10) — no `in_use` on a shift,
  no `is_default` on a schedule, no exchange detail for an approver, and a
  notification about an approval names the subject, not the approval.

**Docs corrected the same day:** `API_DOCUMENTATION.md` §14.2 said the monthly
report sorts by "every count below"; the server's sort keys are the thirteen in
`AttendanceReportService::MONTHLY_SORTS`, and the late and early-departure
counts are not among them.

### 2026-11-11 — work shifts: per-shift rules, built

On branch `work-shifts-rules` in **both** repositories, from piece 3 as the
owner committed it (`06f2f0e` here, `179a41d` in `../erp-dashboard`),
**uncommitted**. Spec `docs/superpowers/specs/2026-11-11-work-shifts-per-shift-rules-design.md`,
plan `docs/superpowers/plans/2026-11-11-work-shifts-per-shift-rules.md`. The
owner found the shift form had no grace, windows, overtime or required hours,
and asked for them per shift: this **reopens S4, S5, S10 and S11** of
`DECISION_ROUND_WORK_SHIFTS.md`, answered as R1–R7 in its new §F.

**Decided (2026-11-11):** per shift (R1); the "late check-out allowance" is the
window for accepting a check-out (R2); overtime is the time after the end once
it reaches a minimum, all of it then counting (R3), counted and shown only
(R4); required hours flag a short day (R5); two graces (R6); rules change as
dated versions so past days keep theirs (R7); a table of versions (R8).

**What was built.** Backend: `shift_rules` (dated versions) and a data
migration giving every existing shift the old company values from
`2000-01-01`; a `ShiftRules` value carried on each expected shift; the six
readers of the company-wide config (the reports, the shift clock, check-in
matching, an exchange's checks) switched to it — a duty opens by its first
shift's rules and closes by its last's; two routes, `POST/DELETE
/api/scheduling/shifts/{shift}/rules` (124 in all, no new permission); the
shift object's `rules` and `rule_versions`; `overtime_minutes` and
`short_minutes` on every day row and `overtime_*` / `short_*` counts on the
monthly report. Dashboard: the shift form takes a start and an **end** time
(«ينتهي في اليوم التالي»), the rules on a new shift, the rule versions on an
existing one («قواعد جديدة من تاريخ», «حذف» before a version starts), an
«عمل إضافي» badge on the list, and «عمل إضافي» / «نقص ساعات» columns on the
three attendance screens. `config/attendance.php` now gives defaults only.

**Rulings while building** (the run's ledger): migrations dated
`2026_11_12_…` (the plan's name collided with `create_shift_changes_table`);
the `created` hook skips while the table does not exist yet (the 2026-11-10
data migration creates `DAY`/`GUARD` first; the backfill covers them);
`effective_from` is stored as a plain date so the unique index holds on SQLite
too; two existing query-count tests allow one more query (the rules' eager
load, still independent of the number of people); the four §5.1 refusals are
domain 422s with their message, as every scheduling refusal (the validation
handler would replace the message); `MyAttendanceDaysTest`'s exact key list
gains the two new fields; the form computes the length from start and end, so
`toShiftBody` is unchanged.

**Deploy:** `php artisan migrate` (the table and its seed). No new permission.

**The final whole-branch review** (a fresh reviewer, the same day) found no
critical issue; four findings were fixed, each with a test that failed first:
changing an **unused** shift's length now carries its versions' required
minutes along (otherwise every day would have read short); a shift's rules are
read once and kept, so the schedules and changes lists no longer query them
per day; a leave or excuse day with presence is **never short** (spec §4.4);
and a cleared rule field blocks the form instead of reaching the API as 0.
Deferred (minor): two saves of one date at once give a 500 instead of the 422;
closing the edit form drops an unsaved new version without asking; an end at
exactly 00:00 reads «ينتهي في اليوم التالي» on the form but not on the list;
a duty's early grace comes from its last shift *with presence*; no test yet of
an exchange's "opened" check under a per-shift window.

**Verification (2026-11-11):** backend `php artisan test` **1528 passed (6534
assertions)**, Pint clean; dashboard `npm test` 402 passed, the build exits 0,
eslint clean on the touched files.

**The browser walk (2026-11-11)**, against the local API after `migrate` (the
two `shift_rules` migrations seeded `DAY` and `GUARD` with the old values), as
HR: a shift created from 22:00 to 06:00 read «المدة: 8 س · ينتهي في اليوم
التالي» and listed at 480 minutes ending 06:00 the next day; a cleared rule
field showed «أكمل قواعد الوردية.» and blocked saving; its rules list read
«منذ إنشاء الوردية» with no «حذف»; a version from tomorrow saved first in the
list with «بواسطة» and «حذف», and deleting it left the first version; with
overtime from 30 minutes and 400 minutes required, the daily board showed a
09:20–16:40 day as 20 late and «عمل إضافي 40 د», and a 09:30–16:10 day as 30
late, no overtime (10 below the minimum) and «نقص ساعات 10 د». No defect was
found. The test shift, the test check-ins and the temporary rules were removed
afterwards.

### 2026-11-15 — work shifts, piece 4: the app, built

On branch `work-shifts-app` in `../alraqi-erp-app` (from its `main`,
`0598ccf`) and `work-shifts-app-api` here (from `work-shifts-rules` as the
owner committed it, `0873ba6`), **uncommitted in both**. Spec
`docs/superpowers/specs/2026-11-14-work-shifts-app-design.md`, plan
`docs/superpowers/plans/2026-11-14-work-shifts-app.md` and the manual
scenarios `docs/manual-test-scenarios/work-shifts-app.md`, all in the app's
repository. It is the last of the four pieces: the app reads the shifts.

**Decided (2026-11-14, the app spec's §3, W1–W23):** build for everyone,
guards and night shifts included (W1); a guards' manager decides an exchange
in the app (W2); a tap that will land outside the schedule says so first and
is never blocked (W3); the employee sees all four figures (W4); the app learns
its duty from a `duty` card on `/api/me/summary` and never works a window out
itself (W5); after a duty's close the check-out is locked and only HR records
it (W6). **Decided 2026-11-15:** a missed check-out the server reports shows
the locked state only, with no extra line on other states; «عرض تفاصيل
اليوم» opens the day the home card shows.

**What was built here** (all additive; no migration, no new route — 124 in
all — and no new permission):

- `/api/me/summary` gains **`duty`** (`MyDuty`, API §17.3): `open_check_in`,
  the check-in a check-out tapped now would close; `missed_check_out`, the
  latest check-in whose close passed with no check-out, reported as far back
  as an open one is looked for and cleared when HR records the check-out
  (`OpenCheckIns::missedBefore`); and `duties`, from the one in progress
  through the next seven days, each with `opens_at`, `starts_at`, `ends_at`,
  `closes_at`, its shifts and its accepted check-in and check-out. The duties
  are the resolver's own (`Duty::runs`), so one-off changes, approved
  exchanges and the rule version of each date apply.
- The day grid's `summary` (`/me/attendance/days` and HR's §14.3) gains nine
  keys, the monthly report's arithmetic: `late_*`, `early_departure_*`,
  `overtime_*` and `short_*` as a count and minutes each, and
  `outside_schedule_count`. Each day row gains `check_in_shift_date`, so a
  guard's second and third days find their duty's records.
- `/me/shift-swaps/options` gives two empty lists to a caller not on a cycle
  schedule (W23); filing keeps its own check.
- API doc §17.3, §17.4 and §19.7, with their examples.

**What was built in the app:** the home card drawn from the duty card by
seven ordered rules, re-read every minute from what the phone holds (an open
check-in and its «يُقبل الانصراف حتى» notice, leave, an open window, the
lock after a close, a missing check-out, a duty done, no window with the next
duty named); the warning sheet before a check-in outside the schedule; the
last duty card kept on the phone for its user and wiped at sign-out, for a
cold start offline; the four figures in the day sheet and the month's
counts; the leave form counting scheduled days; a guard filing an exchange,
«طلباتي»'s exchanges list and the exchange screen; the manager's general
approval screen (`/requests/approval/:approvalId`); notification taps and
refreshes for `shift.*` and `shift_swap.*`. The old "every day, 24 hours"
mirror is removed.

**Rulings while building** are in the run's ledger
(`.superpowers/sdd/2026-11-14-work-shifts-app/progress.md` in the app's
repository), each with its cost if wrong. The ones that touch this
repository: `MyDuty` counts every accepted record of the duty's date, an
early outside-schedule check-in included, as the check-in rule does; the two
exact-shape assertions (`AttendanceEmployeeGridTest`, `MyAttendanceDaysTest`)
gained the additive keys; the new grid tests are in
`MyDaysShiftCountsTest`.

**The final whole-branch review** (a fresh reviewer, 2026-11-15) found no
critical issue. Fixed, each with a test that failed first: an early
outside-schedule check-in did not take the duty on the card; offline across
two duties a phone check-in after a phone check-out was never open; a failed
options read hid «تبديل مناوبة» until restart; «تسجيل حضور خارج الجدول» was
offered on a day whose date already has a check-in. The seven minor findings
were fixed the same day on the owner's ask. Declined, as the spec fixes them:
a night worker on leave today is not shown last night's check-in; the card
can lag the close by up to a minute.

**Deploy:** nothing beyond the code — no migration, no seeder.

**Verification (2026-11-15, the working trees as they stand):** backend
`php artisan test` **1546 passed (6636 assertions)**; app `flutter test`
**1567 passed**, `flutter analyze` 5 infos, all older than this piece.
**Not done:** no run on a device — the manual scenarios are slice 8's to
run — and no commit in either repository.

### 2026-11-15 — work shifts, merged in all three repositories

The entries above say "uncommitted" as they were written; each piece has
since been committed and merged by the owner. Here: `main` is `b3988c2`, the
merge of pull request 9 (`work-shifts-app-api`), carrying piece 3 (`06f2f0e`),
per-shift rules (`0873ba6`) and piece 4's backend part (`dfeaee4`) on top of
pieces 1 and 2 (`6493015`). `../erp-dashboard`: `main` is `a0d1185`, the merge
of its pull request 4 (`work-shifts-rules`). `../alraqi-erp-app`: `main` is
`708311d`, the merge of its pull request 6 (`work-shifts-app`, `c936044`).

**Still not done:** no run of piece 4 on a device. **Next:** the app's
slice 8, pilot hardening (`START_HERE.md` §10 item 1).

### 2026-11-15 — a dev clock, for hand-run scenarios

The owner could not wait hours for a shift's close or days for a guard's duty
to run the manual scenarios. Built on `main`, uncommitted: `php artisan
dev:clock` (`MoveDevClock`) and `App\Shared\Support\DevClock`, bound and booted
first in `AppServiceProvider::register`, with `config/dev_clock.php`.

- The command stores an **offset** from the real clock in
  `storage/app/dev-clock.json` (git-ignored); a boot in `APP_ENV=local` gives
  Carbon a closure that adds it, so the moved clock ticks. Every "now" in
  `app/` is Carbon's; nothing reads `time()` or the database's `NOW()`.
- **Local only, twice:** the command refuses any environment but `local`
  (and `testing`, for its own tests), and no other environment's boot reads
  the file. A testing boot is never moved, so the suite keeps its own clock.
- A moment is wall time in the attendance timezone; a relative one (`+3 days`,
  `tomorrow 08:05`) counts from the moved clock. A move clears the cache, whose
  expiries and rate limits belong to the old clock, and warns when it goes back.
- `--adb=<serial>` sets an emulator to the same moment: automatic time off,
  then `cmd alarm set-time` (no root, so a Google Play image works), falling
  back to `su 0 date`; `--reset --adb` restores the real time and automatic
  time. A failure there fails the command and leaves the server's clock moved,
  saying so.

No migration, no route, no permission. **Verification:** `DevClockTest` (13);
run for real against the local environment — `+3 days` moved `now()` and the
attendance calendar's today in a fresh process, `--reset` returned both — and
against the running emulator (`emulator-5554`, a Google Play image, API 37),
moved two days ahead and back, automatic time on again. **Not done:** no
scenario has been run with it yet; a real phone's clock is still set by hand.

### 2026-11-15 — a full shift no longer a minute short; an attendance scenario pack

**Seconds.** `DutyPresence::split` counted presence from the exact moments, so
a shift worked 09:00:32 to 16:00:10 came out 419 minutes, one short, though
every screen reads 09:00 and 16:00. Now each moment counts as the minute it
reads: the check-in, the check-out and an open check-in's `$now` are truncated
to the minute (on copies, so a record's own moment keeps its seconds). A
check-out at 15:59:10 is still one minute short, as it reads. Every figure
derived from the split — within, short, late, early, overtime, work hours —
follows. No migration, no contract change. **Verification:**
`DutyPresenceTest`, two new cases (21 in the file, passing).

**Scenarios.** [`ATTENDANCE_END_TO_END_TEST_SCENARIOS.md`](ATTENDANCE_END_TO_END_TEST_SCENARIOS.md)
is a hand-run pack across the API, the app and the dashboard (`ATT-*`, P1–P3):
recording and capture, the offline queue, the employee's calendar and notices,
dashboard review and actions, schedule rules and report figures, and the
scheduled jobs, retention and API boundaries, with an execution record. It runs beside the app's work-shifts
device pack (`WS-*`), and the dev clock above is how its time-bound cases are
reached. **Not done:** planned checks only; none has been run.

### 2026-11-21 — Android pushes drawn by the app (device run F2)

The work-shifts device run (2026-11-19, the app's
`docs/manual-test-scenarios/work-shifts-app-run-2026-11-19.md`) found that two
or more pushes stacked in the shade opened nothing when tapped. Confirmed on
`emulator-5554`: Firebase drew each push in no group, Android put them under
an automatic summary (`g:Aggregate_AlertingSection`, flags
`GROUP_SUMMARY|AUTOGROUP_SUMMARY`), and that summary's tap only starts the
app, with no push data. Firebase cannot give a push a group, so the owner
chose to have the app draw every Android push.

- **Here:** `FcmPushTransport` sends no FCM `notification`. The data gains
  `title` and `body`; Android gets `priority: high` (a data message wakes a
  sleeping or closed app only at high priority); iOS gets an APNs `alert`
  with the same text, drawn by the system. `API_DOCUMENTATION.md` §6 says so.
- **In `../alraqi-erp-app`:** every Android push is drawn by the app — in
  front, from the background handler, and with the app's process killed — in
  one group under its own summary, whose tap opens «الإشعارات»; a tap on a
  push that started the app is routed through the local-notifications launch
  details; the manifest names `raqi_approvals` as the default channel
  (background pushes had shown under Firebase's «Miscellaneous»).

No migration, no route, no permission. **Deploy:** the server change and the
app update go out together: an app that only shows a push's `notification`
shows nothing on Android after it. **Verification:** `FcmPushTransportTest`
(2 new cases); the suite passes (1563). On the emulator: four pushes in the
background sit under the app's summary on its channel, no automatic summary;
tapping the stack opens «الإشعارات», one expanded push opens «دوامي», a push
in front is drawn, and one sent with the process killed wakes it, is drawn,
and opens «دوامي» from a cold start. **Not done:** iOS is unchanged in
principle but untested (no `GoogleService-Info.plist`); a real Android phone,
whose battery saver may hold data messages, still to check.

### 2026-11-21 — no pilot until HR, document approvals and evaluation are built

The project owner's ruling: **the pilot is not released now.** Before any
release, three things are finished:

1. **the HR module with all its functionalities;**
2. **document approvals** — the legacy document module onto the approvals
   engine (Stage 2's other half), with «قرأت ووافقت»;
3. **employee performance evaluation** (تقييم الأداء), which neither system has
   and which sets `distinction_grade`.

What changes: the app's slice 8, Batch 4 (the real import) and the pilot (§4.11)
now wait for these three (`START_HERE.md` §10 item 0). The work-shifts device run
of 2026-11-19 stands: its findings F1 and F2 are fixed and merged in both
repositories (app `6c27550`, `79f1a5e`; here `9e843cf`), and its run sheet and
record are in the app (`0c08265`, on its own branch when this was written).

**Answered the same day:**

- **Payroll, السلف and العهد stay out of HR.** The ruling reopens none of them
  (Stage 4 and `EMPLOYEE_APP_REQUIREMENTS.md` §5.2, §5.10 stand).
- **The ERP replaces the legacy document module entirely**, and the legacy
  documents are moved across: the import gains the documents, their files,
  comments and history.
- **The owner will describe the evaluation.** Nothing of it is designed before
  that.

**Not decided yet:** the rest of HR's list (what the app's spec asks of HR and
has no home is the start: §5.8–§5.9, the employee's documents, the dashboard's
list), the documents' own decisions, and the order of the three.

### 2026-11-22 — documents: sent to employees, signed; a stamp per unit

The documents decision round opened on 2026-11-21
([`DECISION_ROUND_DOCUMENTS.md`](DECISION_ROUND_DOCUMENTS.md)). The owner
answered two of its questions, revising one:

- **D10, revised: documents sent directly to employees are in this release.**
  The first answer, on 2026-11-21, was no. This brings in what legacy never
  had: HR or a manager sends a document (a contract, a decision, a
  certificate, a circular) to employees, who read it in the app.
- **D11: «قرأت ووافقت» is a drawn signature.** The app asks every employee to
  draw their personal signature, which is stored securely with their account;
  when they read a document and tap «قرأت ووافقت», that signature is printed at
  the bottom of the PDF. This answers `EMPLOYEE_APP_REQUIREMENTS.md` §8
  question 2 (a signature, not a receipt).
- **Managers' signatures and unit stamps** (the round's §H): every
  organisational unit, at every level, has its own official stamp; every
  manager has a personal signature; a manager approving as the manager of a
  unit prints that unit's stamp with their own signature beside it. The stamp
  belongs to the unit and stays when the manager changes. This replaces
  legacy's approval card, which prints the approver's section stamp and no
  signature.

What changes: the employee app gains document screens for every employee
(receive, read, sign) whatever D12 answers, and a signature pad; the ERP gains
stored signatures and a stamp per unit, and prints both into PDFs.

**Not decided yet:** the round's other 22 questions, eleven of them new, raised
by these rules (D14–D24): when the signature is drawn and how it changes, what
confirms a signature (a tap, or the fingerprint or password), whether an
employee can refuse, who sends to whom, whether a document is approved before
it reaches employees and whether المدير العام approves those too, the signed
copy of a circular sent to many, which stamp a manager of several units uses,
a rejection on the PDF, who uploads stamps, and whether a manager's signature
is drawn or scanned.

### 2026-11-22 — documents: D14–D24 answered

The owner answered the eleven questions the signature and stamp rules raised
([`DECISION_ROUND_DOCUMENTS.md`](DECISION_ROUND_DOCUMENTS.md) §G, §H):

| | Answer |
|---|---|
| D14 | The signature is **drawn the first time** the employee signs a document (a manager's, at their first approval) |
| D15 | **An employee cannot delete their own signature.** A permission of its own deletes one, and **it is never given to HR**; the owner then draws a new one at their next signing |
| D16 | **Every signature is confirmed** by fingerprint, face or password, for «قرأت ووافقت» and for a manager's approval alike; «قرأت ووافقت» is offered once the document is opened to its end |
| D17 | **An employee can refuse to sign, and must give a reason** |
| D18 | **Only HR sends documents to employees.** A newcomer does not receive what was sent before they joined |
| D19 | **No approval is required** before a document reaches employees; المدير العام is not required on those documents, work certificates included |
| D20 | **No company-wide circulars as documents.** General announcements go out **as notifications** |
| D21 | **A manager manages one unit only** |
| D22 | **A rejection carries the unit's stamp and the manager's signature too**, as legacy prints its stamp on a rejection |
| D23 | **Only the admin uploads units' stamps** |
| D24 | **Managers draw their signature** like every employee |

What changes beyond the documents module: the org chart gains a rule (one unit
per manager: the dashboard and the import enforce it, D27), and legacy's
broadcast, left on legacy for v1 (`LEGACY_TO_ERP_MAPPING.md` §9), is built in
the ERP as announcements (D26).

**Not decided yet:** D1–D9, D12 and D13 (the first part of the round, from
moving the old documents to the switch); D25–D27, which these answers raise
(what a document sent without approval carries, the announcements, the one-unit
rule on the org chart); and parts of D18, D20, D21 and D23 (several recipients
per document, a check code, filing in the employee's record, a unit with no
stamp, an approver with no unit, the company seal).

### 2026-11-22 — documents: the rest of the round answered, and decision 15 reopened

The owner answered the documents round's first half and its §J
([`DECISION_ROUND_DOCUMENTS.md`](DECISION_ROUND_DOCUMENTS.md)), and clarified
two earlier answers:

| | Answer |
|---|---|
| D1 | The 20 people on legacy documents are **matched by hand** to their ERP employees |
| D2 | The owner **deletes the pending legacy documents**; none moves. Only decided documents move |
| D3 | The صادر counters and the reference sequences **continue** |
| D4 | **Every manager creates documents**, at every level |
| D5 | The creating manager **names the managers who sign**; only unit managers can be named; **المدير العام's decision is final** |
| D6 | A manager's rejection is recorded; **المدير العام decides** |
| D7 | A document **can be deleted until someone signs it** |
| D8 | **An advanced creation mechanism matching the company's templates**, with a filter when choosing one |
| D12 | **Document screens in both the app and the dashboard** |
| D13 | **No date yet** for moving the documents |
| D15 | Confirmed: nobody deletes, replaces or redraws their own signature; deleting one is **the system administrator's permission**, never HR's |
| D16.3 | Clarified: **the app does not force reading to the end**; reading is the employee's responsibility |
| D18.2 | **One employee per document** |
| D21 | A non-manager **cannot be an approver**; a manager whose unit has no stamp **is told it is missing** |
| D23.2 | The company's seal **is the stamp of الإدارة العامة** |
| D25 | A document needing a stamp is **approved by a manager first**; the HR manager is enough |
| D26 | **Announcements** by the system administrator and the HR manager, to everyone, to managers only, or to one unit, **with a title, a text, files and images** |
| D27 | **One unit per manager**, enforced on the dashboard; the import keeps the first unit and leaves the second vacant; **no one acts for a vacant post**, not even the manager above |

D20 (a check code, and filing signed documents in the employee's record) was
not understood as written; it is rewritten in the round with worked examples
and waits for an answer.

**What changes beyond documents:** D27.3 reverses half of decision 15
(`START_HERE.md` §9, ratified 2026-09-23 and built): today the manager above
stands in for a vacant post in leave approvals, shift-swap approvals and the
direct manager the app shows. The round's **D28** asks how far the new rule
reaches and what happens to such a request; nothing built is changed until it
is answered.

**Not decided yet** (the round's §K): D28–D32 (the reach of D27.3, who in HR
sends to employees, the last word on documents to employees and on المدير
العام's own documents, the details of deleting, the company's real forms and
the template filter), and the open parts of D3, D9, D20, D21.2 and D26.

### 2026-11-22 — documents: D20 and D28 answered; decision 15 stays

Three more answers in [`DECISION_ROUND_DOCUMENTS.md`](DECISION_ROUND_DOCUMENTS.md):

- **D20.2, C — a QR code to check a document.** Every signed PDF carries a QR
  code; anyone who scans it reaches a public page of the ERP, without signing
  in, that says whether the document is genuine and shows its kind, number,
  date and signers, nothing of its content. This is the ERP's first page open
  without an account.
- **D20.3, A — signed documents filed on the employee's record.** Every
  document sent to an employee is filed automatically on their record
  (الملف الوظيفي), under the type HR picks when sending. A refused document is
  filed too, clearly marked refused, with its reason. The types to pick from
  are still to be listed (the round's §K).
- **D28, D — decision 15 stays as built** (ratified 2026-09-23, `START_HERE.md`
  §9). When a unit has no manager, the manager of the unit above approves
  leave requests and shift swaps and is the direct manager the app shows; a
  manager's own requests go to their superior. D28 is an exception to D27.3,
  which therefore holds for documents only (a manager never signs or stamps
  for a unit they do not manage). **No built code changes; the approval logic
  is not to be touched.**

**Not decided yet** (the round's §K): D29–D32 (who in HR sends to employees,
the last word on documents to employees and on المدير العام's own documents,
the details of deleting, the company's real forms and the template filter), the
filing types of D20.3, and the open parts of D3, D9, D21.2 and D26.

### 2026-11-22 — documents: D20.2 revised, no check code

The owner cancelled the QR code of D20.2 the same day: **signed PDFs carry no
check code and no QR, and there is no public check page.** The ERP keeps no
page open without an account. The document's printed number is how HR finds a
paper and compares it (D20.2 answer A, `DECISION_ROUND_DOCUMENTS.md`).

### 2026-11-22 — documents: the decision round closed

The owner answered the round's last questions
([`DECISION_ROUND_DOCUMENTS.md`](DECISION_ROUND_DOCUMENTS.md) §K), "as
recommended" except D3:

| | Answer |
|---|---|
| D3.2 | **Legacy's six صادر counters are not mapped onto ERP units.** Each unit's counter starts empty; its first document's number is typed by hand from the paper register (legacy's first-number rule), and the counter carries on from it. The reference sequences, which belong to no unit, carry on as they are |
| D3.3 | **Only documents made from a template take a صادر number**, as legacy; uploaded documents do not |
| D3 وارد | **Typed by hand**, as legacy: an optional field with no counter |
| D9 | The HR templates **stay documents**; the HR round decides which change the employee's record. **طلب إجازة is retired** (its old documents move). The pay templates stay documents |
| D20.3 | The filing types gain **قرار تعيين، قرار ترقية، شهادة عمل، إنذار** |
| D21.2 | A manager whose unit has no stamp **cannot approve until the admin uploads it** |
| D26 | An announcement to a unit **also reaches the units below it** |
| D29 | **Every manager inside HR** (the HR manager and the managers of HR's sections) sends documents to employees |
| D30 | A document to an employee that goes through approvals: **the last approver HR names decides**. A document المدير العام creates: **approved once every manager he named has signed**; their rejections are recorded and change nothing |
| D31 | **The creator or the system administrator** deletes before the first signature; it leaves every list, the audit trail keeps it; **its صادر number is never reused** |
| D32 | Templates are **filtered by category and searched by name**; **the admin builds them** on the dashboard |

**The round is closed.** Awaited, not a decision: **the company's forms** for
the templates (D32.1); until they come, a layout follows legacy's fields and
its generic layout. D13 (when the documents move) has no date; the build does
not depend on it.

**Next:** the documents design, written from the round, then its plan. HR's
list and the evaluation still wait for their own rounds (`START_HERE.md` §10
item 0).

### 2026-11-22 — documents: the design written

`docs/superpowers/specs/2026-11-22-documents-design.md`, from the closed round.

- **Templates: a page editor on the dashboard** (the owner's pick of three). The
  admin writes each form's page, with the letterhead fixed and the fields placed
  in the text. A form the editor cannot draw can keep a hand-made layout, as
  legacy's طلب شراء does.
- **The approvals engine is used as it is** (D28). Documents have their own
  approve and reject endpoints: the missing-stamp hold, the first signature, the
  fingerprint or password, and the card printed in the same transaction. An
  observer on the engine's steps refuses a document decision made through the
  general endpoints.
- **mPDF alone** prints everything. Legacy's decisions move as a read-only
  history, not as engine approvals.
- **Eight pieces**: foundations, documents between managers, templates and
  numbers, documents to employees, announcements, the dashboard, the app, the
  import.
- **Corrected by the builder check:** the employee import names no unit
  managers today, so D27.2 has nothing to apply to yet (it is HR work).

**Open, six questions** (the design's §19): answered the same day, below.

### 2026-11-22 — documents: the design's questions answered; four workflows

The owner answered the builder check's six questions and clarified that
**four workflows are kept apart** (the design's §1.4):

| | Workflow | Rule |
|---|---|---|
| 1 | An HR document to an employee | Sent **directly** by one of HR's managers (D29 stands) to one employee. **No approval, no approver, no المدير العام.** The employee signs «قرأت ووافقت» (or refuses with a reason) and that completes it. **Only the employee's signature** is printed, no stamp |
| 2 | Leave | As built, **unchanged** |
| 3 | Shift swaps | As built, **unchanged** |
| 4 | A document needing management approvals | A manager names the managers who sign, **in order only** (no parallel), then المدير العام decides |

This revises the round's D19.1, D25, D30.1 and I.1 (each marked on its line).
The other answers:

| | Answer |
|---|---|
| صادر register | **The creator's إدارة**, as legacy; sections and offices share it |
| Document chains on the general approvals screens | **Hidden**, through one optional visibility rule in the approvals module that leave and swaps do not declare. Nothing in how approvals are decided changes |
| Reassigning a document's step | **The system administrator only** |
| PDFs the printing cannot open | **Converted on the server** (`qpdf` or Ghostscript), refused if that fails. **The production server needs one installed** |
| Filed contracts and decisions | عقد العمل, قرار تعيين, قرار ترقية **behind the salary permission**, as Sham Cash |

**Next:** the plans, piece by piece (the design's §17), starting with the
foundations.

### 2026-11-22 — documents piece 1 (foundations) built

Plan `docs/superpowers/plans/2026-11-22-documents-foundations.md`, built on
branch `documents-foundations` (not yet committed or merged), backend only.

- **Signatures** (`/api/me/signature`): drawn once, encrypted, seen only by
  their owner. **Only the system administrator** deletes one
  (`/api/hr/employees/{employee}/signature`), and the deleted version is kept.
- **Units' stamps** (`/api/documents/stamps`): uploaded by **the system
  administrator only**, encrypted, every version kept, with the list of units
  still without one.
- **The letterhead** (`/api/documents/letterhead`), with
  `documents.templates.manage`.
- **Permissions**: `documents.view` and `documents.templates.manage`, no
  seeded role. The two "system administrator only" rights are not
  permissions, so no role can be given them.
- **One unit per manager**: naming someone who already manages a unit is
  refused, with the unit's name. `php artisan departments:managers-of-several`
  lists existing cases. Decision 15 and the approvals engine are untouched.
- **mPDF**, a private folder per print, and the **upload check** that
  converts a PDF the printing cannot open. **The production server must have
  `qpdf` installed** (or Ghostscript, `DOCUMENTS_PDF_REPAIR=ghostscript`);
  without it such PDFs are refused at upload.

Documented in `API_DOCUMENTATION.md` §20 and the Postman collection's
"Documents - foundations" folder. **Next:** piece 2's plan, documents between
managers.

### 2026-11-23 — documents piece 2 (documents between managers) built

Plan `docs/superpowers/plans/2026-11-22-documents-between-managers.md`, built on
branch `documents-between-managers` (not committed), backend only.

- **Sending** (`POST /api/documents`): a unit's manager uploads a PDF or photo
  (20 MB) with up to 10 supporting files and names 1–10 approvers in signing
  order; المدير العام is added last as the deciding step. Optional وارد number,
  unique in the creator's إدارة register.
- **Deciding** (`POST /api/documents/{document}/decision`): approve or reject
  with a note and a confirmation (biometric, or the account's password). Checks
  in order: the turn, the unit managed now, the unit's stamp, the signature,
  the confirmation. **428** means no signature is drawn yet: the app opens the
  pad, posts it, and retries. A missing stamp is a 422 and tells the system
  administrators once per unit. Each decision prints a card (stamp, signature,
  name, date, note) on the last page and rebuilds the printed copy.
- **The boxes** (incoming with the caller's turn first, outgoing, all with
  `documents.view`), show, file, comments, supporting files, and deleting
  (creator or system administrator, before any signature; 410 afterwards).
- **The one approvals-module change**: an optional visibility contract
  (`RestrictsApprovalVisibility`, with `ApprovalPolicy` and
  `ApprovalListController`) that only documents implement: document chains are
  out of `GET /api/approvals` and of `approvals.view` alone. Leave and swaps
  are untouched, and how the engine submits, decides, withdraws and reassigns
  is unchanged.
- **The guard** (`DocumentStepGuard`): a document step cannot be decided
  through the general approve/reject endpoints (422), and reassigning one is
  the system administrator's alone, to a unit's manager (the deciding step: to
  المدير العام only).
- **Notifications**: `document.approved`, `document.rejected`,
  `document.rejected_by_manager`, `document.stamp_missing`; approvers keep the
  engine's `approval.step_pending` / `approval.step_assigned`.

**Deploy:** `php artisan migrate` (three tables); nothing else is new.
Stamps must be uploaded before managers sign (piece 1's list).

Documented in `API_DOCUMENTATION.md` §20.5–§20.13 and the Postman collection's
"Documents - between managers" folder. **Next:** piece 3, templates and
numbers.

**Two owner rulings after piece 2's final review (2026-11-23), built before it
closes** (documents design §7.8 and the two 2026-11-23 rows of §19):

- **Documents ignore inactive units.** A manager counts only for a non-deleted,
  **active** unit (`UnitManagers::unitOf`), except المدير العام, who counts
  whatever the root's flag. So a manager of an inactive unit cannot create a
  document, be named an approver or sign; a waiting step whose approver's unit
  was deactivated is the administrator's to reassign. The one-unit-per-manager
  rule still counts inactive units.
- **The system administrator closes a stuck document as «لم يُستكمل»**
  (status `7`). The engine freezes a route when the document is sent, so a
  promotion to المدير العام can leave one nobody can move (he already signed a
  named step, or created it). `POST /api/documents/{document}/close` takes a
  reason (3 to 500 characters), cancels the approval, and tells the creator
  (`document.not_completed`), who sends it again. The closed document keeps its
  cards, printed copy and numbers; its وارد is free again, its صادر is not
  reused; deleting it is not offered. `GET /api/documents/attention` lists the
  pending documents no one can move (`former_general_manager`,
  `approver_manages_no_unit`), each with its step and holder, for reassigning or
  closing. Both are behind the Gate ability `documents.close`, defined false and
  passed only by the super-admin bypass: never a permission row.
- **A deleted approver is flagged.** An approver whose employee record was
  deleted (HR's soft delete leaves him as his unit's manager) manages no unit
  (`UnitManagers::unitOf`), so a document waiting on him is listed on the
  attention list as `approver_manages_no_unit`; a deleted المدير العام reads as a
  vacant post (owner, 2026-11-23).
- **The approvals engine's one further addition**:
  `ApprovalService::cancel()` and `SkipReason::ClosedByAdministrator = 6`. Not a
  route, called only by the documents' close; leave and shift swaps never use
  it, and nothing else in the engine changed.

No new migration (the same three tables). Documented in `API_DOCUMENTATION.md`
§15.8 and §20.14 (and §20.5–§20.13 where they touch it), and in two requests in
the Postman folder "Documents - between managers".

### 2026-11-26 — documents piece 3 (templates and numbers) built

Plan `docs/superpowers/plans/2026-11-23-documents-templates-numbers.md`, built on
branch `documents-templates` (not committed), backend only.

- **Templates and categories** (`/api/documents/templates`, `…/template-categories`):
  a template is a page with placeholders (chips) and a list of fields. Any
  signed-in account reads the active ones (they are forms, not records); writing
  and the preview need `documents.templates.manage`. A template needs a
  category; template names and category names are each unique. **Every edit
  bumps the version, activating and deactivating included**; a template ever
  used by a document is not deleted, only deactivated.
- **The page is cleaned on save** by a maintained library
  (`symfony/html-sanitizer`) against a whitelist: text, lists, tables, chips,
  page breaks, and only two style properties (alignment, size 8–36 pt). Images,
  links, scripts and anything that could make the printer read a file are
  removed. Typed markup in a **value** prints literally. The page is at most
  200 KB.
- **Fields keep legacy's keys** (`text`, `textarea`, `number`, `date`, `select`,
  `table`), so legacy's 20 templates move one to one (piece 8); a table's rows
  are stored keyed by column, not by position. Empty optional values print
  nothing; numbers print as typed; dates print `Y/m/d`.
- **Printing**: A4, right to left, **template pages in DejaVu Sans** (as
  legacy's template pages, not Amiri; with mPDF's automatic Arabic font some
  letters copied out of the PDF came out garbled), the letterhead on every page
  when the template shows it. **Only the pages:** piece 2's cards keep mPDF's
  automatic Arabic font (XB Riyaz; `PdfSession`'s `autoLangToFont` is on for
  them), so the cards' Arabic loses some letters when copied or searched.
  **The cards' font is a follow-up for the owner** (moving them to DejaVu Sans
  is a change to piece 2's printer, not made here). The printer **fetches
  nothing** (no file, no URL), so no page or value can make it read one.
  **On a template document printed with a footer image the cards sit 32 mm
  from the page's foot** (not piece 2's 6 mm), so they do not cover the
  company's footer; the value is stored with the document so a rebuilt copy is
  identical. **Nor do they cover the page's own text** (ruling R17): the
  document also stores where its last page's text ends, and cards that would
  come within 5 mm of it go on a new page. Uploads keep legacy's placement
  (their text end is unknown).
- **Creating from a template** (`POST /api/documents` with `template_id`
  instead of `file`): the values are checked against the template **as it is at
  sending**, and the document records the version whose page was printed. A
  `field_values` that is not an object is refused («بيانات المستند غير صالحة.»,
  also on an upload), so a malformed request cannot burn a number. Empty values
  are served as `{}`. **A `for_employees` template is not offered between
  managers and creating from it is refused**: its flag puts it on HR's send
  screen (piece 4) and allows the recipient placeholders, which would print empty
  here. A refused request writes nothing and takes no number.
- **صادر**: one counter per إدارة (its sections and offices share it), legacy's
  rules: the first number of a cold register is typed; a typed number already on
  any document of the register (deleted ones included) is refused; a typed
  number above the counter moves it, below is taken as is; nothing typed gives
  the next. Claimed in the creation transaction under a lock, so two managers
  never get the same number; the unique index is the last guard and answers the
  same words. **`GET /api/documents/numbers/next` is a suggestion only**: the
  form sends `export_number` only when the creator typed one; a number taken
  meanwhile answers «مستخدم». An account with no employee gets «لا يوجد موظف
  مرتبط بهذا الحساب.».
- **The reference** `PREFIX-year-0001`, from a sequence per prefix and year in
  Damascus time (the year turning starts again at `0001`), claimed after the
  صادر number. Only template documents get a number or a reference; uploads keep
  both empty.
- **سجل الصادر** (`GET /api/documents/registers/{department}`): the إدارة's own
  manager or `documents.view`; deleted documents are listed and marked «محذوف».
  The caller is refused (403) **before** the unit is judged (422 for a section),
  so a unit's level is not told to someone who may not read registers. The list
  search now also matches the reference and the صادر number.
- **Endpoint paths** sit under `/api/documents/…` beside the stamps and the
  letterhead, not at the design's `/api/document-templates`.
- **Audit**: the four new records are logged and readable with `documents.view`
  (the audit gate admits read permissions only).

**Calls made in the plan, for the owner to check:** the ten listed in the plan's
last section — the `for_employees` rule, the 32 mm floor, the sanitising
library, every edit bumping the version, the category and unique-name rules,
legacy's field keys, empty values printing nothing, DejaVu Sans, the endpoint
paths, and who reads templates.

**Deploy:** `composer install` (adds `symfony/html-sanitizer`) and
`php artisan migrate`. Then:

- **PHP 8.4 or later on the production server:** the sanitiser's parser changes
  there, and it was tested on 8.2. Re-run
  `tests/Unit/Documents/TemplateBodyTest.php` on the production PHP.
- **MySQL 8.0.20 or later:** Laravel's `upsert`, which the counters use, writes
  `values()`, deprecated there (a warning, not a failure). The connection option
  `use_upsert_alias` removes it where MySQL supports it (MariaDB does not).
- **Open, the owner's wording:** an unreadable letterhead image (a corrupt file
  already stored) answers a **500** with an English message, for the preview and
  for creating a document from a template. It needs Arabic copy.

Documented in `API_DOCUMENTATION.md` §20.15–§20.16 (and §20.5–§20.8 where they
touch it), and in the Postman collection's folder "Documents - templates and
numbers". **Next:** piece 4, documents sent to employees and their signatures.

### 2026-11-26 — documents piece 4 (documents to employees) built

Piece 4 of the documents module is built on branch `documents-employees`
(spec `docs/superpowers/specs/2026-11-22-documents-design.md`, plan
`docs/superpowers/plans/2026-11-26-documents-to-employees.md`; **nothing
committed**, the owner's rule). It is workflow 1 of the design's §1.4: one of
HR's managers sends a document to **one employee**, with **no approval**: the
engine is never called, and the employee signs «قرأت ووافقت» with their drawn
signature or refuses with a reason. Each answer is filed on the employee's
record. The decisions as built:

- **Who sends.** The manager of the HR unit (the unit whose code is
  `config('leave.hr_unit_code')`) **or of any unit under it**. An inactive unit
  in the middle of the chain still counts; the sender's **own** unit must be
  active. With no HR unit, nobody sends.
- **Who receives.** One employee who is **Active**, has an **active account**,
  and is not the sender. A recipient who stops being Active after sending can
  still answer while they can sign in; nothing takes a sent document back.
- **What it carries.** A title, an optional description, the recipient, the
  filing type, and either a file (piece 2's intake rules) or a `for_employees`
  template with its values (it claims its صادر number and reference from the
  sender's إدارة, as piece 3). **No وارد number, no approvers and no supporting
  attachments**: each is refused.
- **Statuses.** بانتظار التوقيع (4) on sending, then موقّع (5) or مرفوض من
  الموظف (6). Both answers are final. Two taps, or two phones, or the sender's
  deletion at the same moment: the row is locked, exactly one wins, and the
  other hears «هذا المستند ليس بانتظار توقيعك.».
- **Signing.** No drawn signature gives **428**; the client draws it
  (`POST /api/me/signature`) and sends the same request again. Confirmation is
  piece 2's (biometric or password). The signature block is one mark in a frame
  of the cards' size, centred at the foot of the last page, with «قرأت ووافقت»,
  the signature, the name and the date and time.
- **The administrator never answers for the employee**, though the gate lets
  them through: the service refuses anyone who is not the recipient. They may
  **delete** a sent document before it is answered.
- **Comments.** The recipient never reads or writes the thread, **even if they
  also hold `documents.view` or are the system administrator**; the sender and
  `documents.view` keep it.
- **Deleting.** The sender or the administrator, only while it awaits the
  signature; after an answer, 422. A deleted document answers **410** to its
  recipient, signing and refusing included.
- **Filing on the record.** One row per answer, in the answer's transaction:
  the **printed copy** when signed, the **copy as sent** when refused, marked
  «مرفوض». Nothing is copied; the row points at the document's file
  (`employee_documents.document_id`, new). The filing types offered when
  sending are **عقد العمل, أخرى and four new ones**: قرار تعيين (9), قرار ترقية
  (10), شهادة عمل (11), إنذار (12).
- **The filed list** (`GET /api/hr/employees/{employee}/filed-documents` and
  its file) shows every row of the record, imported intake files included.
  **The salary gate**: عقد العمل, قرار تعيين, قرار ترقية and the Sham Cash photo
  read only for a caller whose `hr.employees.viewSalary` reaches that employee;
  the list leaves them out and their file answers 403; another employee's row
  is 404.
- **Notifications**, once the transaction has committed: the recipient is told
  of a document awaiting their signature; the sender is told when it is signed
  and when it is refused (with the reason).
- **Documents between managers are unchanged**: their behaviour is kept; the tests of pieces 2–3 pass unchanged.

**Calls made in the plan, for the owner to check:**

1. The filing types offered when sending are Contract, the four new ones and
   Other; the ID images, certificate, Sham Cash photo, personal photo and CV are
   intake files, not documents an employee signs.
2. A document to an employee carries no وارد number and no supporting
   attachments (the design gives them to documents between managers).
3. The employee's signature block is drawn in a frame of the cards' size,
   centred at the foot of the last page; the design fixes what it shows, not its
   frame.
4. Sending has its own endpoint, `POST /api/documents/to-employee`, rather than
   sharing `POST /api/documents`.
5. The filed list shows every row of the record, imported intake files included.
6. Comments are refused to the recipient, whatever else they hold.
7. A recipient who stops being Active after sending can still answer while they
   can sign in.
8. The filed list's paths are `/api/hr/employees/{employee}/filed-documents…`,
   beside piece 1's signature routes, not the spec's `/api/employees/{id}/…`.

**Rulings made while building:** the controller and resource of the filed list
live in the HR module; the HR-membership rule follows the unit tree as stored;
`DecideDocumentRequest` now shares the confirmation rules with the new answer
requests through one trait (rules, messages and behaviour identical, its tests
unchanged), a small touch on piece 2's decision request.

**Deploy:** `php artisan migrate` (one column, `employee_documents.document_id`).
No new package, no seeder.

Documented in `API_DOCUMENTATION.md` §20.17 (and §20.5–§20.13, §6 and §8.6 where
they touch it), and in the Postman collection's folder "Documents - to
employees". **Next:** piece 5, announcements (documents design §17).

### 2026-11-28 — documents piece 5 (announcements) built

Piece 5 of the documents module is built on branch `announcements` (spec
`docs/superpowers/specs/2026-11-22-documents-design.md` §12, plan
`docs/superpowers/plans/2026-11-28-announcements.md`; **nothing committed**,
the owner's rule). It is D26: the system administrator or the HR manager sends a
title, a text and files to a chosen audience, and each recipient is told by a
notification. A new module, `app/Modules/Announcements`, with two tables. The
decisions as built:

- **Who sends.** The system administrator, and the manager of the **HR unit
  itself** while that unit is active. A gate ability, `announcements.send`,
  never a permission row.
- **The audience**, resolved **once, when sent**: every active account linked
  to an employee; or the managers of active units (the root's whatever its
  flag); or one unit **and every unit under it**, whatever the flag of the
  units in between. Only active accounts of non-deleted employees; the sender
  is left out. An audience of nobody is refused. Someone who joins later does
  not get it.
- **What it carries.** A title (≤ 150), a plain text (≤ 5000), up to ten files
  of any common type (≤ 20 MB each); a file whose type starts with `image/` is
  shown as a picture.
- **Delivery.** One transaction writes the announcement, its recipient rows (in
  bulk, 500 at a time, the same few queries for 30 accounts or 300), its files
  and one inbox row each (`announcement.sent` «إعلان», the text cut to 200
  characters). A failure anywhere leaves no row, no file and no notification;
  the pushes follow the commit.
- **Reading.** A recipient lists and opens what they received under
  `/api/me/announcements`; the first open sets `read_at`. Anyone else gets
  **404**, even the administrator. A sender lists what they sent with its
  recipient count; the administrator sees every announcement.
- **Deleting.** The sender or the administrator soft-deletes it, with
  `deleted_by`. It leaves every list and answers **410** «حُذف هذا الإعلان.»
  to whoever opens it, a notification's tap included. Recipient rows and files
  are kept. No editing.
- **The approvals, leave, scheduling and documents modules are unchanged**, and
  so is `NotificationService`; every earlier test passes unchanged.

**Calls made in the plan, for the owner to check:**

1. "The HR manager" is the HR unit's own manager, not the managers of HR's
   sections: D26.1 says "the HR manager", where D29 (sending documents) said
   every manager inside HR.
2. The sender is not among their own recipients; they see it in their sent list.
3. Recipient rows are written in bulk, not audited one by one; the announcement
   itself is audited.
4. "Managers" means the managers of active units, as documents count managers.
   A vacant post reaches no one.
5. Files of any common type, up to 10, each ≤ 20 MB.
6. The text is plain text; formatting would need piece 3's editor and sanitiser.
7. The administrator sees every announcement in the sent list, so they can find
   one to delete.

**Rulings made while building:** the sender's 403 is raised by the request and
the controller in its own words, not by a `can:` middleware (whose refusal is
the generic one); two messages the plan did not word, «حدد الوحدة المستهدفة.»
(a unit audience without a unit) and «لا تُحدد وحدة إلا لإعلان موجّه إلى
وحدة.» (a unit with another audience); a deleted announcement answers 410 on
the sender's side too; the sender's name is their employee's, or the account's
email for the administrator. After the final review: a deleted sender's
account no longer breaks the lists; the notifications go 500 to an insert, like
the recipient rows, so a company-wide audience stays under MySQL's placeholder
limit; the audience is read inside the sending transaction; `can.delete` is
offered only to a current sender; a deleted file is 404. **One shared change:**
`AttachmentStore::store()` now deletes the file it wrote when the attachment's
row fails to save (documents and leave benefit too; their tests are
unchanged).

**Deploy:** `php artisan migrate` (two tables). No new package, no seeder, no
permission.

Documented in `API_DOCUMENTATION.md` §21 (and §6, §10), and in the Postman
collection's folder "Announcements". **Next: piece 6, the dashboard's screens.**

### 2026-11-30 — documents piece 6 (the dashboard's screens) built

Plan `erp-dashboard/docs/superpowers/plans/2026-11-30-documents-dashboard.md`,
built natively on branch `documents-dashboard-api` here and `documents-dashboard`
in `erp-dashboard` (**nothing committed**, the owner's rule). Every documents
and announcements screen of the design's §15.2 is on the dashboard.

**Backend additions** (the owner approved them on 2026-11-30; additive, the
Documents module and the Me route file only; the approvals engine,
`ManagementChain`, leave and scheduling untouched):

- `GET /api/me/documents-abilities`: what the screens may offer the caller
  (creates documents, the unit and its register, reads its register, sends to
  employees, sends announcements, is the system administrator). A hint for the
  menus; every endpoint still checks for itself.
- `GET /api/documents/approvers`: whom a unit's manager may name, exactly as
  sending accepts. **Also requires an active account**, since the engine
  refuses an approver who cannot sign in (`ApproverResolver::ensureCanAct`);
  the test that sends every listed approver caught it.
- `approval_id` on a document, so the administrator can reassign a stuck step
  from the dashboard.
- The «جميع المستندات» filters of the design's §7.7: kind, unit with its
  sub-units (by the creator's unit), creator, template, Damascus dates.
- `GET /api/documents/statistics` (`documents.view`): counts by status, the
  documents created in each of the last 12 months, the 10 latest.

Documented in `API_DOCUMENTATION.md` §20.7, §20.8, the new §20.18, §6 (two
dashboard taps), §10; Postman folder "Documents - dashboard support".

**The dashboard:**

- the boxes (الواردة, الصادرة, مستنداتي, جميع المستندات), with search and the
  filters in the URL, and the statistics page;
- a document's page: the PDF in the browser's viewer, the details, the route
  with its decisions, the attachments, the comments, approve and reject,
  «قرأت ووافقت» and refuse (all confirmed with the account password; the
  signature pad opens on a 428 and the same request is sent once more),
  deleting;
- the administrator's stuck documents: the attention list, reassigning a step
  and closing «لم يُستكمل», on the list and on the document's page;
- creating a document by upload or from a template (category chips, search,
  the form drawn from the fields, the صادر number offered and sent only when
  typed, approvers in signing order from the approvers list, attachments);
- HR's sending to an employee, and «وثائق الموظف» on the employee's page with
  the administrator's signature card (dates only, delete with a reason);
- templates and categories, with **the page editor** (TipTap 3.35.1: headings,
  bold, italic, underline, alignment, lists, font sizes 8–36 pt, bordered
  tables, a line, page breaks, placeholder chips), the fields editor and the
  server's preview; a chip whose field is gone is named before saving;
- سجل الصادر, the units' stamps, the letterhead;
- announcements: sending (with a confirmation), the sent list, «إعلاناتي»;
- every `document.*` notification, `approval.step_*` on a document and
  `announcement.sent` open their screen; document rows in «بانتظار قراري» show
  the document's own status and a missing-stamp badge.

**Calls made in the plan, for the owner to check:** the thirteen in the plan's
last section (TipTap, "activity" as documents per month, the two notification
taps, marks shown as the route's steps, the client-worded copy, the pickers
leaning on `hr.employees.view` and `departments.view`, blank table rows
dropped, reassigning from both screens, the announcement confirmation, no
«توقيعي» page).

**Rulings made while building** (the full list is in the plan's ledger): the
approvers list also requires an active account; a refused mark keeps a 422
(a wrong password is one) in its modal and closes on 403/404/409/410; the
template editor's unsaved changes are guarded by its own back button and the
browser's leave warning (the app's `BrowserRouter` has no navigation blocker);
the stamps table has no level column (the list sends only the number);
**سجل الصادر rows do not open their document**: the register row carries no
document id, and adding one is a backend change for the owner to decide.

**Not done here:** the per-screen browser checks of the plan. No dev server
ran, and the scenarios need several real accounts; they are in the dashboard's
`docs/MANUAL_DASHBOARD_TEST_SCENARIOS.md` §18.2 (E2E-021–E2E-035) for a walk
with the owner signing in.

**Verified (2026-11-30):** backend `php artisan test` 1993 passed, 1 skipped, 0
failed; `vendor/bin/pint --test` passed. Dashboard `npm test` 479 passed, 0
failed; `npm run build` passes (with a public `VITE_API_URL`, as
`vite.config.js` requires); `npm run lint` adds no problem in any file this
work touched (it is red on `main`, ≈1094 problems, mostly `react/prop-types`).
TipTap sits in the template editor's lazy chunk, not the main bundle.

**Deploy:** backend: nothing new (no migration, no package). Dashboard:
`npm install` (adds TipTap).

**Next:** piece 7, the app's screens.

### 2026-12-01 — documents piece 6 closed: the walk, two reviews, and what piece 7 must send

Piece 6 was walked in the browser with the owner signing in (E2E-021–E2E-035;
every part but two is walked, see `TECHNICAL_DEBT.md`) and reviewed twice
across both repositories. The fixes are merged. Two of them change what the
**app** must send, so piece 7 starts from these:

- ⚠️ **`POST /api/me/signature` requires `confirmed_by`** (owner's ruling,
  2026-12-01; `API_DOCUMENTATION.md` §20.1). The app's pad sends, beside
  `signature` and `drawn_on: 1`:
  - `confirmed_by: 1` when the employee confirmed with the device's biometric,
    as for signing; or
  - `confirmed_by: 2` and `password`, the password the employee just typed for
    the decision or the signing that answered 428.

  Without `confirmed_by` the server answers **422 «تأكيد الهوية مطلوب.»**; with
  a wrong password **422 «كلمة المرور غير صحيحة.»**, and nothing is stored. A
  signature is permanent, so nobody at an unattended signed-in session may store
  one for its owner.
- ⚠️ **The password is checked before the 428** on `POST /api/documents/{id}/decision`
  and `/sign` (§20.9, §20.17). A wrong password is now a 422 before the pad, not
  a 428. The app's retry is unchanged: on 428, draw, store with the same
  confirmation, send the same request once more.
- The pickers for a document's recipient and a reassigned approver list only
  employees who can sign in: `GET /api/hr/employees?has_account=1` (an active,
  not deleted account). The approvers list (§20.18) follows the same rule.

**Deploy for piece 6:** run `php artisan db:seed --class=PermissionSeeder` (it
adds `documents.view` and `documents.templates.manage`, and only adds); no
migration. Dashboard: `npm install` (TipTap).

**Deferred:** every finding left for later is in
[`TECHNICAL_DEBT.md`](TECHNICAL_DEBT.md), with its fix, including the owner's
check that every manager of a unit under HR who should send documents holds
`hr.employees.view`.

**Next:** piece 7, the app's screens.

### 2026-12-03 — documents piece 7 (the app's screens) built

Piece 7 is built in `../alraqi-erp-app` on branch `documents-app` (plan
`docs/superpowers/plans/2026-12-03-documents-app.md` there; **nothing
committed**, the owner's rule). **No backend change**: everything the app needs
already exists, §20.18 included.

**What was built:**

- **Deciding and signing.** A document at the user's turn opens from
  «بانتظار قراري» (its row shows the status line and «لم يُرفع ختم وحدتك» when
  the unit has no stamp) or from its push. The screen shows the PDF
  full-screen from a card, the details, the route, the attachments and the
  comments. «موافقة»/«رفض» for a manager, «قرأت ووافقت»/«رفض» for an employee,
  with the confirmation sheet: the fingerprint or face, or the account
  password. On a 428 the pad opens, the signature is stored **with the same
  confirmation** (no second prompt), and the request is sent once more.
- **Creating.** «طلب جديد» → «مستند»: a PDF, a photo or a template (with its
  fields and صادر number), up to 10 approvers in signing order, up to 10
  supporting files. «مستند إلى موظف» for HR's senders: the recipient, the
  filing type, a file or a template.
- **Reading.** «طلباتي» gains a «المستندات» kind (what the user sent);
  حسابي gains «مستنداتي» (sent to the user, by status) and «توقيعي» (view
  only). Announcements open from their notification.
- **Notifications.** `document.*` and `approval.step_*` about a document open
  it; `announcement.sent` opens the announcement; `document.stamp_missing`
  shows its text.

**The owner's six answers (2026-12-03):** no new tab, documents live in
الطلبات and حسابي; only the fingerprint or face is `confirmed_by: 1`, never the
phone's PIN; up to 10 supporting attachments from the app; announcements from
their notification only; files the app cannot draw show a note; a document's
PDF can be shared through the share sheet.

**What piece 6 asked of the app, done:** `POST /api/me/signature` sends
`confirmed_by` (and `password` when it is 2); a wrong password is a 422 before
the pad; the recipient picker asks `GET /api/hr/employees?has_account=1`.
D-16 is closed.

**Calls made in the plan** (its last section, for the owner to check): among
them, the pad is hand-drawn with no package; a 409 when storing the signature
shows its message and resends once; a mark whose answer is lost re-reads the
document before saying anything; the share folder keeps the last file until
the next share or sign-out; the home screen is unchanged; the full «الواردة»
box is not drawn in the app — **piece 8's plan should decide** whether legacy
documents, which a manager reaches only in `box=incoming`, need that list.

**New packages:** `local_auth` 3.x (biometrics) and `share_plus` 12.x.
**Platform setup:** Android's `MainActivity` is a `FlutterFragmentActivity` and
the manifest asks `USE_BIOMETRIC`; iOS's `Info.plist` has
`NSFaceIDUsageDescription`.

**Not verified here:** `flutter build apk --debug` could not run in the agent's
sandbox (Gradle could not open a loopback socket); the owner runs it. The
manual scenarios are in the app's
`docs/manual-test-scenarios/documents-app.md`, three of them on a real phone.

**Next:** piece 8, moving legacy documents.

### 2026-12-03 — documents: the creator signs first, while sending

The owner asked that a manager may choose themself as an approver of their
own document (decision D33 in `DECISION_ROUND_DOCUMENTS.md`). Built on branch
`doc-approval-updates` in the three repositories (plan
`docs/superpowers/plans/2026-12-03-documents-creator-signs-first.md`;
**nothing committed**, the owner's rule). **The approvals engine is not
changed.**

- **Backend.** `POST /api/documents` takes `sign_first` with the decision's
  confirmation (§20.6). The route opens with the creator's own step, which
  the engine records skipped as the requester's; Documents puts the
  creator's approval card on it and prints the copy in the same transaction.
  The stamp, the password and the signature are checked first (428 for a
  first signature), and a refusal stores nothing. The document reads the step
  approved; the approvals screens still read it skipped. The creator may
  still delete until another approver acts; المدير العام may sign first, naming
  one manager at least. `abilities.signs_when_sending` tells the clients.
- **Dashboard.** «أوقّع أولاً عند الإرسال» on إنشاء مستند, the creator as the
  first row, the password modal «التوقيع والإرسال», the pad on a 428.
- **App.** The same switch and row on «مستند جديد»; «إرسال للاعتماد» opens the
  mark sheet «التوقيع والإرسال» (fingerprint or password), the pad on a 428,
  and the existing uncertain line on a lost answer.

**Checked:** backend suite 2021 passed (1 environment skip); dashboard 512
tests and the build; app 1880 tests, analyze at its 5 standing issues. **Not
checked:** the dashboard in a browser and the app on a phone (scenarios
DOC-NEW-03 and DOC-NEW-04 in the app's `documents-app.md`).

### 2026-12-14 — the official holiday calendar (tasks piece 1)

The first piece of the tasks module (spec
`docs/superpowers/specs/2026-12-13-tasks-design.md` §10; performance round P4),
built ahead of the tasks themselves because a task's due date on a holiday needs
it. Built on branch `holiday-calendar` in the backend and the dashboard (plan
`docs/superpowers/plans/2026-12-13-holiday-calendar.md`; **nothing committed**,
the owner's rule). The app is not changed: it reads its days from the server.

- **Backend.** `official_holidays` and `/api/scheduling/holidays` (anyone
  signed in reads; `holidays.manage` writes; at most 31 days, no overlap, past
  dates allowed). `work_schedules.observes_holidays`: weekly schedules on, the
  guards' cycle off, editable. On a holiday a schedule that observes holidays
  gives **no shift**, after HR's one-off change (which still wins) — so the
  grid shows «عطلة» with the holiday's name (`holiday`), never absent; a leave
  across it charges a day fewer; nobody is reminded; a check-in that day is
  outside the schedule. Nothing stored is re-derived. The calendar endpoint
  gains `source: holiday` and `holiday`.
- **Dashboard.** «العطل الرسمية» under «الورديات والجداول», the switch
  «تُطبَّق عليه العطل الرسمية» on the schedule form, the holiday's colour and
  name on التقويم, and «عطلة رسمية: {name}» on an employee's attendance grid.
- **Deploy.** `php artisan migrate`, then `php artisan db:seed
  --class=PermissionSeeder`; give `holidays.manage` to HR's role.

**Checked:** backend suite 2080 passed, 1 environment skip, Pint clean (three
`DocumentPrinterTest` cases failed in two earlier full runs and passed alone and
in the last run — flaky, untouched here); a fresh-context review of both
branches (no critical or important finding; the report's work for a month
without a holiday and the holiday's audit gate fixed after it); the two
migrations on MySQL (`OFFICE` and `NIGHTS` observe holidays, `GUARD` not);
dashboard 523 tests and the build; a browser walk on the local API (E2E-036 to
E2E-038 in the dashboard's scenarios: add, overlap refused, delete; the
calendar and the grid; the switch both ways). **Not checked:** the app on a
phone on a holiday date (`ATTENDANCE_END_TO_END_TEST_SCENARIOS.md` with
`dev:clock`) — the cases are pinned by `HolidayAttendanceTest` and
`LeaveOnHolidaysTest`.

**Next:** piece 2, the tasks core.

### 2026-12-15 — the tasks core (tasks piece 2)

The tasks themselves (spec `docs/superpowers/specs/2026-12-13-tasks-design.md`
§4–§7, §11, §13; plan `docs/superpowers/plans/2026-12-15-tasks-core.md`), on
branch `tasks-core` cut from `holiday-calendar` — §7 needs piece 1's holidays.
**Nothing committed**, the owner's rule. Backend only: the app's and the
dashboard's screens are piece 5.

- **Built.** The module `app/Modules/Tasks` and six tables (`tasks`,
  `task_submissions`, `task_extensions`, `task_collaborators`,
  `task_comments`, `task_events`). `/api/tasks` (API doc §22, nineteen
  routes): a unit's manager gives an active employee with an account in their
  subtree a dated task with files and collaborators; the assignee's first
  open marks it seen (then it is cancelled, not deleted); the assigner edits
  until done — the due date only by an extension — cancels with a reason (as
  may المدير العام) and keeps the collaborators; the assignee starts, submits
  (with a file when required) and asks for more time; **the reviewer** — the
  assigner while still above the assignee, else the assignee's current
  manager — accepts (done on the submission's date) or returns with a reason,
  and decides extensions; the parties comment with files; every file streams
  to whoever sees the task. The **effective due date** moves past days off,
  holidays and approved leave, worked out on every read. Twelve `task.*`
  notifications; `tasks:daily-reminders` at 08:00 company time (due on the
  next working day, one overdue digest, review passing to a new reviewer).
  `/api/me/summary` gains `tasks {due_today, overdue, awaiting_my_review}`.
  No permission: who may do what follows the org tree.
- **Decisions the plan took** (D1–D10, API doc §22.10): a due date today or
  later; active people with accounts only; no accept while an extension is
  pending; the passed reviewer comments; the 08:00 run tells a new reviewer
  once; a submitted task is never overdue; "tomorrow" is the next working
  day; the reviewer's queue is `view=to_review`; comments open until locked;
  no model audit — `task_events` is the record.
- **Deploy.** `php artisan migrate` (six tables). No seeder, no permission. The
  scheduler already runs; the 08:00 command joins it.

**Checked:** backend suite 2149 passed, 1 environment skip (an earlier run
had the three flaky `DocumentPrinterTest` cases of piece 1 fail; they pass
alone and in the last run). Pint clean. The six migrations on MySQL;
`route:list --path=api/tasks` shows the nineteen routes. A fresh-context
review of the branch found two faults, both fixed with a test that failed
first: a reviewer the review had passed to (the assignee moved) could not
open, list or download what they review; and a task the assignee had
started or submitted without opening it could still be deleted — any act of
the assignee now marks it seen. 69 task tests (`tests/Feature/Tasks`) pin the roles, every refusal, the effective due
date, the reminders and the card. **Not checked:** any screen — there is none
until piece 5.

**Next:** piece 3, recurring tasks.

### 2026-12-16 — recurring tasks (tasks piece 3)

Weekly and monthly tasks (spec `docs/superpowers/specs/2026-12-13-tasks-design.md`
§5.7, §8; plan `docs/superpowers/plans/2026-12-16-recurring-tasks.md`), on
branch `recurring-tasks` cut from `tasks-core`. **Nothing committed**, the
owner's rule. Backend only: the screens are piece 5.

- **Built.** `task_series` and `tasks.series_id` (one occurrence per series
  and due date). `/api/tasks/series` (API doc §22.11, eight routes): a unit's
  manager sets up a task weekly on a weekday or monthly on a day (31 → the
  month's last day) from a start, with an optional end, files stored once and
  shown on every occurrence; the assigner edits what is not generated yet
  (never the assignee nor the start) and its files; the assigner or المدير
  العام stops it. Each occurrence is an ordinary task, made 6 days (weekly) or
  7 days (monthly) before its due date by `tasks:generate-occurrences` at
  08:00 company time — before the reminders — and at once when a series is
  created or edited. Every run checks each series first: the assignee gone or
  terminated, or the assigner no longer above them, **stops** it and tells the
  assigner once (`task.series_stopped`); a suspended assignee or an inactive
  account **skips** that occurrence and the series resumes; a collaborator no
  longer available is left off that occurrence. Missed days are never made
  up. An occurrence names its series, lists its files, and `GET
  /api/tasks?series_id=` lists them.
- **The owner's answers** (Q8–Q12, spec §15): suspended = skip and resume;
  files once on the series; the assignee never changes; generation at 08:00;
  a schedule edit takes effect from the next week (Saturday–Friday) or month,
  never two occurrences in one — asked after the review found an edit could
  give two.
- **Deploy.** `php artisan migrate` (`task_series`, `tasks.series_id`). No
  seeder, no permission. The 08:00 command joins the scheduler.

**Checked:** backend suite 2180 passed, 1 environment skip. Pint clean.
`route:list --path=api/tasks` shows 27 routes. A fresh-context review of the
branch found two faults, both fixed with a test that failed first: an edit
sending only the weekday (or day of the month) was accepted and changed
nothing — it is now refused; and a series that had ended was still checked
every morning, so a later termination sent its assigner a stale «توقفت مهمة
متكررة». 100 task tests
(`tests/Feature/Tasks`) pin the schedule (the month's end, leap years), one
occurrence per date however many runs, skip and resume, the single stop
notice, edits that leave made occurrences alone and never double a week or
month, who sees and acts, and the
series' files from an occurrence. **Not checked:** the migrations on MySQL —
the local MySQL server was not running; the deploy's `migrate` is their first
MySQL run. Any screen — there is none until piece 5.

**Next:** piece 4 (reading for others: `TaskPerformance`, `TaskLocks`, the
statistics, spec §9), then the app's and the dashboard's screens (piece 5).

### 2026-12-17 — reading for others (tasks piece 4)

What the evaluation and HR read from the tasks (spec
`docs/superpowers/specs/2026-12-13-tasks-design.md` §9; plan
`docs/superpowers/plans/2026-12-17-task-performance.md`), on branch
`task-performance` cut from `recurring-tasks` (piece 3 committed as `bc00ff1`
and `5a1e479`). **Nothing committed**, the owner's rule. Backend only: the
screens are piece 5, and the evaluation that calls the lock is not designed yet.

- **Built.** `TaskPerformance::summarise` — per employee and period: counted,
  on time, late, not done, awaiting review, not yet due, cancelled, returns,
  approved extensions, the ratio (on time + ½ late) ÷ counted, and whether the
  criterion applies (3 counted or more). `TaskPerformance::evidence` — the
  counted tasks behind it, with their dates, returns and extensions.
  `TaskLocks::lockThrough` — the evaluation's approval locks the counted tasks
  up to a date, storing the date and result each was counted by
  (`tasks.locked_due`, `tasks.locked_outcome`) and the employee's last
  approved date (`task_lock_marks`), so an approved period never changes.
  `GET /api/tasks/statistics` (API doc §22.12) — HR's counts and ratios per
  employee, unit and in total, never a task's contents, under the new
  `tasks.statistics.view` (row-scoped).
- **The owner's answers** (Q13–Q16, spec §15): a locked open task is still
  worked, reviewed, edited and commented, keeps its result as at the lock, and
  cannot be cancelled, deleted or extended (a pending extension is withdrawn
  at the lock); the statistics place and reach a person by their current unit;
  an open task is not counted until its date passes; the statistics list only
  people with tasks in the period.
- **Deploy.** `php artisan migrate` (`tasks.locked_due`,
  `tasks.locked_outcome`, `task_lock_marks`), then `php artisan
  db:seed --class=PermissionSeeder`, then give HR's role
  `tasks.statistics.view` company-wide.

**Checked:** backend suite 2208 passed, 1 environment skip. Pint clean. `route:list
--path=api/tasks` shows 28 routes. 128 task tests (`tests/Feature/Tasks`) pin
the period by effective due date (a Friday due date counted on Saturday), the
ratio, not yet due, the lock's stored date against leave approved later, what a
locked task allows and refuses, and the statistics' reach by current unit, the
departed, the filters and the absence of contents. A fresh-context review of
the branch found two ways an approved period could still change, both fixed
with a test that failed first: a task the lock left out (a holiday moved it
past the period) moving back in when the holiday was removed — it now counts
in the next open period; and an accept stamped in the lock's own second
reading as done — the result is now stored at the lock. **Not checked:** the
migrations on MySQL — the local MySQL server was not running; the deploy's
`migrate` is their first MySQL run. Any screen — none until piece 5. The lock is
called by nothing yet: the evaluation will call it.

**Next:** the app's and the dashboard's screens (piece 5), then the
evaluation's design, which reads only spec §9.

### 2026-12-15 — the tasks in the dashboard (tasks piece 5, first half)

The dashboard's screens (spec `docs/superpowers/specs/2026-12-13-tasks-design.md`
§12.2; plan `docs/superpowers/plans/2026-12-15-tasks-dashboard.md` in
`erp-dashboard`), on branches `tasks-dashboard-api` here (cut from
`task-performance`, piece 4 committed as `06153f9` and `07ecadd`) and
`tasks-dashboard` in the dashboard (cut from `holiday-calendar`). Committed on
both, nothing pushed.

- **Built, the API.** `GET /api/tasks` takes `state` (`open`, `closed`; the
  closed ones latest first) and `search` (the title). `GET
  /api/tasks/collaborators/search` finds a collaborator by name or number, two
  characters or more, for managers only (API doc §22.2).
- **Built, the dashboard.** «المهام»: «مهامي» and «مشترك فيها» for every
  employee; «المهام المسندة», «بانتظار مراجعتي», «مهام وحدتي», «إسناد مهمة»
  and «المهام المتكررة» for whoever manages a unit; «إحصائيات المهام» under
  `tasks.statistics.view`. The lists show as rows or as columns by status. A
  task's page carries exactly the acts its `abilities` allow. The thirteen
  `task.*` notifications open their task, their series, or «مهامي».
- **The owner's answers** (Q17–Q20, spec §15): own tasks on the dashboard for
  everyone; collaborators by search; the two list filters; a read-only column
  view.
- **Deploy.** Nothing to migrate or seed beyond piece 4's.

**Checked:** backend suite 2223 passed, 1 environment skip; Pint clean. Dashboard 577
tests passed, lint clean, production build done. The screens were walked in the browser as eight test
people against a throwaway SQLite database: giving a task with a file and a
collaborator from another unit, starting, submitting, an extension, returning,
accepting, editing, commenting, a weekly series from its setup to its stop, the
manager above, the columns with one request blocked, the statistics, two
cancels while the assignee's page was open, a due date on a holiday, the phone
width and dark mode. The walk found one defect, fixed: a moved due date was
drawn day first inside the Arabic text. A fresh-context review of the whole
change found four more, each reproduced and then fixed: an extension decision
refused because the task had moved on closed its window without a word; a
notification about the task already open changed nothing on the page; a refused
series file or collaborator said only that validation failed; and the lists had
no link a keyboard could reach.
**Not checked in a browser:** a review that passes, a series the system stops,
and the taps other than «أُسندت إليك مهمة», «أُعيدت إليك المهمة» and «تم إلغاء
المهمة» — E2E-046, E2E-047 and E2E-051 of the dashboard's manual pack cover
them. The migrations on MySQL, still.
**Deferred minors:** the sidebar's own item does not clear a list's filters; an
assignee who manages a unit gets a link to a series that refuses them; text
near 5000 characters with line breaks may be refused by the server; a
hand-made collaborator search with broken UTF-8 lists every active employee,
to a manager only; the unit filter's empty and failed states are not in Arabic
or not shown; field errors are not announced to screen readers.

**Next:** the app's task screens, as their own plan; then the evaluation's
design, which reads only spec §9.

### 2026-12-16 — the tasks in the app (tasks piece 5, second half)

The app's screens (spec `docs/superpowers/specs/2026-12-13-tasks-design.md`
§12.1; plan `docs/superpowers/plans/2026-12-16-tasks-app.md` in
`alraqi-erp-app`), on branch `tasks-app` there, cut from `318c239`. No backend
code changed, no new package, nothing to migrate.

- **Built.** «المهام», from a tile in الخدمات and a card on الرئيسية: «مهامي»,
  «مشترك فيها», and for a manager «المسندة» with the review queue, what they
  gave, their unit's tasks and the recurring ones. A task's page carries the
  acts its `abilities` allow: start, submit with files, ask for and decide an
  extension, accept, return, cancel, delete, comment. Giving a task, once or
  repeating; reading and stopping a recurring one. Task notifications open
  their task, their series, or «مهامي».
- **The owner's answers** (Q21–Q24, spec §15): a tile in الخدمات, the tab bar
  unchanged; the review queue in the tasks screen, its count on the home card;
  Word and Excel files through the phone's share sheet; recurring tasks
  created, read and stopped, their editing left to the dashboard.
- **When an answer is lost.** An act reads the task again before it says
  anything; a create says where to look first, and opens that list over the
  form.

**Checked:** app suite 2190 passed, 12 skipped; analyze clean; debug APK built.
The app's own task calls were run against this branch's server on a throwaway
SQLite database: giving with a file and a collaborator, seeing, starting, a
submission refused for want of a file and then sent, a return, an extension, an
accept, a comment, a delete, a cancel, and a weekly and a monthly series up to
their stop. The screens were drawn in both themes with test data, and each looked
at in one of them. A
fresh-context review of the whole change found five faults, each reproduced by
a test and then fixed: PDFs and images could be shared out of the app; leaving
a task while an act was on its way left the lists old and the server's message
unsaid; a refused file's line moved to the next file when it was removed; an
upload was cut off at three minutes whatever its size; and after a lost create
the only way to look was to drop the form.
**Not checked:** anything on the emulator or a phone — the camera, a HEIC
photo, the share sheet, pushes, two accounts on one phone. The app's
`docs/manual-test-scenarios/tasks-app.md` covers them. The migrations on MySQL,
still.
**Deferred minors:** a failed pull on an open task says nothing; after a failed
refresh of a long list, «retry» asks for the next page; a comment may show
twice for a moment; the overdue digest does nothing when «المهام» is already
open on another list; Android's back drops a half-written note or comment
without asking. The documents screens still cut an upload off at three minutes.

**Next:** the evaluation's design, which reads only spec §9.
