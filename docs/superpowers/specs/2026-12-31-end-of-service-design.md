# End of service (إنهاء الخدمة) — design

> **Status: approved by the owner (2026-12-31).** Parts 1 and 2 of §13, the backend
> that ends a service and the return to work, are built on branch
> `end-of-service`; part 3, the dashboard, on `end-of-service-dashboard` in
> `../erp-dashboard`. None is merged.
> Piece 3 of the HR module's ten. Source of the decisions:
> [`DECISION_ROUND_HR.md`](../../DECISION_ROUND_HR.md) (H13…H17), and the owner's
> choice of 2026-12-31 that the system closes the service by itself (§3).
> Points marked ⚙️ are the designer's calls, not the owner's answers; §14 lists
> the ones worth checking.

---

## 1. Intent

**What it is for.** Someone who leaves does so with a reason, a date and an
approval; they keep no access afterwards; and nothing they held is left without
an owner. This is the designer's reading; the round does not state it.

**Who it is for.** HR, who records it; المدير العام, who approves; the direct
manager, who has to hand the work over.

### 1.1 Goals

1. Everyone who leaves has a reason and a last day (H13).
2. Nobody's service is ended without المدير العام, except for a death or a
   transfer (H14).
3. The account stops after the last day without anyone having to remember.
4. No unit is left with a manager who has gone (H16).
5. What was still open is known before the last day, and recorded after it.
6. Someone who returns keeps one record, with both periods on it (H17).

### 1.2 Non-goals

- **The resignation request in the app** (H15): it belongs to piece 4, the
  administrative requests. It will end in the record designed here (§4.4).
- End-of-service pay, and which date seniority counts from: piece 10. Both dates
  are kept, so HR's open answer (H17) holds nothing up here.
- العهد and السلف: pieces 8 and 9 add their own lines to the handover list.
- Entering the 216 former employees of the October workbook. ⚙️
- Writing the letter or certificate of service: the Documents module does it.
- Deleting an employee: still only for a record entered by mistake.

### 1.3 Anti-goals

- **Someone who has left and can still sign in,** because a person or a step was
  forgotten.
- **An employee who learns of it from the system** before anyone has told them.
- **A return that erases the first period,** or counts the months between as
  absence.

---

## 2. What exists today

- `employees.status` نشط، موقوف، منتهي الخدمة, and one `termination_date`. Whoever
  may edit an employee may set either, with no reason, no approval, and one
  without the other. The evaluation already has to list people who left with no
  last day, and people still active after theirs.
- Setting منتهي الخدمة disables the account and ends its sessions, on every path.
  A date alone does not: scheduled shifts stop after it, and the account works on.
- Back to نشط does not enable the account: that is a person's decision.
- A manager who has left still holds the unit, so requests keep reaching them
  until someone changes it. One person manages one unit at most.
- Approvals waiting for them stay theirs until reassigned (`approvals.reassign`).
- A task's assignee is fixed when it is made. A recurring series stops by itself
  when its assignee leaves.
- The current posting stays open after someone leaves.
- One `hire_date`, which the first تعيين posting follows. A return today would
  overwrite it, or be refused.

---

## 3. Approaches

| | | |
|---|---|---|
| **1 — chosen** | **The system closes it** after the last day, once approved | Nobody has to remember. Things may still be open, so HR is reminded beforehand |
| 2 | HR reviews the handover list and presses «إغلاق» | Each case is checked by a person, but forgetting leaves the access open |
| 3 | Reason and date added to the employee form | Least to build, but no approval, no handover, and no second period |

---

## 4. Ending someone's service

### 4.1 What HR records

| Field | |
|---|---|
| Reason «السبب» | required: استقالة، إنهاء من الشركة، انتهاء عقد، نقل إلى شركة شقيقة، تقاعد، وفاة، أخرى |
| Company | required for a transfer: its name |
| Explanation | required for «أخرى» |
| Last day «آخر يوم عمل» | required; past, today or later, not before the hire date |
| Their unit | required if they manage one: the new manager, or «يبقى شاغراً» (§5) |
| Note | optional; HR and المدير العام read it |

- One open record per person: a second is refused (**409**) until the first is
  closed, refused or cancelled.
- ⚙️ The signed paper, if there is one, goes on the employee's papers as any
  other does. This form takes no file.

### 4.2 Its states

| State | Meaning |
|---|---|
| بانتظار الاعتماد | with المدير العام; nothing has changed for the employee |
| معتمد | approved, and the last day is not over; they work as usual |
| مغلق | the service has ended (§6) |
| مرفوض | المدير العام refused, with a reason; the employee stays |
| ملغى | HR withdrew or cancelled it, with a reason; the employee stays |

- **A death or a transfer is approved as it is recorded** (H14).
- ⚙️ **If the last day passes with no decision, they stay employed and keep their
  access,** and HR is reminded (§8). Approving it then closes it at once, with
  the last day as recorded. HR can make someone موقوف meanwhile, as today, to
  stop their access.
- Withdrawing is for whoever recorded it, before the decision, as in every
  approval. ⚙️ After that, and until closing, any holder of the permission may
  cancel; if it was approved, المدير العام is told.
- ⚙️ A different reason or last day needs a new record and a new approval. The
  choice about the unit may change until closing without one.
- After closing, HR may correct the reason, company, explanation, note and last
  day, which stays before any return. The correction is in the audit log, and the
  approval stays as it was.
- An employee with an open record cannot be deleted until it is cancelled.

### 4.3 The approval

It runs on the approvals engine with one step, المدير العام, so it arrives in
«الموافقات» on the dashboard and in the app. The line reads «إنهاء خدمة: أحمد …»
over «استقالة · آخر يوم 2027-01-31»; the dashboard opens the whole record for
whoever holds the step.

- The approver is the manager of the top unit, الإدارة العامة. With the post
  empty, or its holder without an account, sending is refused as for any approval.
- ⚙️ **The step cannot be reassigned to someone else,** or H14 could be passed by.
  If the post changes hands meanwhile, HR withdraws it and records it again.
- ⚙️ When المدير العام records it themself, it is approved as it is recorded.
- ⚙️ **المدير العام's own service cannot be ended here** while they hold the post:
  «عيّن المدير العام الجديد أولاً». Then it goes to the new one. The top post is
  never left empty through this.
- ⚙️ `approvals.view` alone does not show these: they are read by whoever
  recorded it, whoever decides it, and holders of the permission (§9).

### 4.4 Where a resignation will come from

Piece 4's request, once the manager and HR have accepted it, creates this record
with the reason استقالة and the day the employee asked for. Whether المدير العام
still has to approve it is settled there.

---

## 5. The unit they manage

This is the one thing that stops it (H16): the record is not accepted until HR
names the next manager or chooses «يبقى شاغراً».

- The choice takes effect **at closing**, not before.
- The next manager must be نشط, must not manage another unit, and must have no
  open record of leaving.
- With «يبقى شاغراً», requests go to the next manager up, as with any empty post.
- ⚙️ Someone with an open record of leaving cannot be made a unit's manager:
  otherwise the question would come back unasked.
- If the unit was given to someone else before closing, that stands.
- ⚙️ If the person named can no longer take it on the day, for example because
  they manage another unit by then, the service is still closed, the post is left
  empty, and HR is told. An open account is the worse of the two.

---

## 6. Closing

**When.** After the last day ends in company time. ⚙️ If a shift of theirs runs
past midnight, once its attendance is closed, which is four hours after the shift
at the latest, so they can still check out. If the last day has already passed
when it is approved, at once. A command runs every hour, so a missed run is made
up by the next.

**What happens,** all of it or none:

1. The unit goes to the next manager, or is left empty (§5).
2. What is still open is written on the record (§7).
3. Their own leave and shift-swap requests that nobody has decided are closed as
   withdrawn. ⚙️ Swaps need this most: a colleague is waiting for an answer.
4. The status becomes منتهي الخدمة, the account is disabled and every device is
   signed out, by the rule that exists today.
5. Their current posting ends on the last day.

- `termination_date` is written **at approval**, so that shifts, swaps and
  evaluations plan around it, and is removed if the record is cancelled.
- From approval on, ⚙️ they get no contract reminder and their manager is asked
  for no opinion on renewing, unless the record is cancelled.
- One that fails does not stop the others. It is tried again the next hour, and
  HR is told once.
- Attendance recorded after the last day, when an approval came late, is kept.

---

## 7. The handover list

Worked out from the system whenever it is read, and fixed on the record at
closing. **It warns and never stops** (H16).

| Line | Until closing | What to do |
|---|---|---|
| Open tasks assigned to them | count and titles | their manager cancels them and gives them to someone else |
| Recurring series assigned to them | count | nothing: they stop by themselves |
| Approvals and documents waiting for them | count | reassign each |
| Evaluations they have still to enter | count | enter them before the last day, or the next manager up does after the deadline |
| Their own undecided leave and swaps | count | closed by the system (§6) |
| Approved leave after the last day | dates | nothing |
| What is left of this year's leave | days | HR settles it |
| Their unit | the choice made | §5 |

- ⚙️ HR sees the lines without holding the permissions of those modules, but only
  counts, titles and dates. Opening a task or a document needs its own right.
- عهد and سلف join it when they are built (H16).
- For a death or a last day already past, it is the same list, fixed at once.

---

## 8. Who is told, and when

| To | When |
|---|---|
| المدير العام | it waits for them, by the approvals' own notifications; an approved one is cancelled |
| Whoever recorded it | approved or refused |
| The direct manager | at approval: the name and last day, **not the reason** |
| HR | 7 days and 1 day before the last day, with how many things are still open ⚙️; the last day passed with no decision; closed, with what stayed open |
| The next manager | when the unit becomes theirs |

- HR here is everyone holding the permission, counting whom they may see.
- ⚙️ **The employee is told nothing by the system,** and the last day is left out
  of what the server sends them about themself. Telling them is a person's job.
- A reminder is marked before it is sent, as with contracts, so that it goes once.
  With a shorter notice than 7 days, only the reminders still ahead are sent.

---

## 9. Permissions

**One new permission: `hr.separations.manage` — «إدارة إنهاء الخدمة».** It records,
withdraws, cancels, corrects, returns someone to work, and reads the page with
the reasons and notes. It is row-scoped like the employee family and given to no
role automatically.

- ⚙️ **Nobody records, cancels or reads their own,** the administrator included,
  as with contracts. So it needs at least two holders, with `hr.employees.view`.
- Whoever records must be linked to an employee, since an approval has a
  requester.
- With `hr.employees.view` alone one sees what is seen today: the status and the
  last day. ⚙️ The reason, note and handover need the new permission, in the audit
  log too.
- ⚙️ **منتهي الخدمة and the last day leave the employee form.** The server refuses
  (**422**) both ways through `hr.employees.update`: ending, and bringing back.
  نشط and موقوف stay there.

---

## 10. Returning to work

«إعادة إلى العمل», on the record of someone منتهي الخدمة. HR gives the return
date, unit, title, grade and employment type; the old ones are filled in to start
from.

- The return date is after the last day and not in the future. ⚙️ It needs no
  approval, as hiring needs none.
- **The same record, with a new period** (H17). Nothing from before changes:
  postings, contracts, papers, attendance and evaluations.
- `hire_date` becomes the return date and the last day is cleared. The first hire
  date stays readable, and the record shows **«فترات العمل»**, each with its first
  and last day and, for whoever may see it, the reason.
- The days between two periods are not employment: no absence in attendance, no
  days in an evaluation. Someone who left and returned in one quarter is
  evaluated once, on the days they worked.
- A new posting, تعيين, starts on the return date. Correcting `hire_date`
  afterwards moves that one, never the first period's.
- ⚙️ A contract from the earlier period counts as ended on the last day, whatever
  it says, so they show as needing a new one.
- **The account stays disabled** until someone who may manage accounts enables it,
  as today. The form says so, and offers it to someone who may.
- They do not get their old unit back: that is a separate edit.
- A closing made by mistake is put right the same way, with a return on the day
  after the last day. ⚙️ Both stay on the record; nothing is erased.

---

## 11. Someone who left before this

Whoever is منتهي الخدمة with no record keeps their status. The page lists them
under **«بلا سبب مسجَّل»**, and HR completes the reason and last day. ⚙️ That
needs no approval and changes neither the status nor the account: it writes down
what has already happened. The same serves someone added as منتهي الخدمة from the
start, which stays possible for old employees. Until it is completed, they cannot
be returned to work, because the end of their first period is unknown.

---

## 12. Data and endpoints

**`employee_separations`** (new): `employee_id`, `reason`, `company` (nullable),
`explanation` (nullable), `starts_on` (nullable: the period's first day, written
at closing), `last_day`, `note` (nullable), `status`, `next_manager_id`
(nullable), `leave_vacant` (nullable), `recorded_by`, `cancelled_by`,
`cancel_reason`, `approved_at`, `closed_at`, `handover` (JSON, at closing),
`notified_7_at`, `notified_1_at`, `overdue_notified_at`, `failed_notified_at`,
timestamps. Indexed on `(employee_id, last_day)` and `(status, last_day)`.

- **A closed record is a finished period,** so periods have no table of their own;
  the present one is `hire_date` to `termination_date`.
- One person's are written under a lock on the employee. When an approval is
  involved it is locked first, as leave does.
- Nullable timestamps only, but the framework's own: MariaDB rewrites others.
- The migration changes no existing row.

| | Endpoint | Who |
|---|---|---|
| GET | `/api/hr/separations` | manage; the page, with the count of each state; filters: state, reason, unit, last day, name or number |
| POST | `/api/hr/employees/{employee}/separations` | manage |
| GET | `/api/hr/separations/{separation}` | manage, or whoever holds the approval's step; with the handover list |
| PATCH | `/api/hr/separations/{separation}` | manage; the unit's choice before closing, the corrections after |
| POST | `/api/hr/separations/{separation}/cancel` | manage |
| POST | `/api/hr/employees/{employee}/return` | manage |
| GET | `/api/hr/employees/{employee}/periods` | `hr.employees.view`, scope |

- Approving, refusing and withdrawing use the approvals' own endpoints.
- The server serves the reasons and what each asks, so a new one needs no release.
- Notification types: `separation.decided` (whoever recorded it),
  `separation.approved` (direct manager), `separation.cancelled` (المدير العام),
  `separations.attention` (HR), `unit.manager_assigned` (next manager).

---

## 13. Screens, order and tests

**A page «إنهاء الخدمة»** under الموارد البشرية:

```
إنهاء الخدمة   [ بانتظار الاعتماد 2 ] [ معتمد 3 ] [ مغلق 41 ] [ بلا سبب مسجَّل 6 ]

الموظف        السبب            آخر يوم                    ما زال مفتوحاً
أحمد …        استقالة          2027-01-31 (بعد 31 يوماً)   4 مهام، موافقتان    [عرض]
سعاد …        نقل إلى أصل       2027-01-05 (بعد 5 أيام)     لا شيء               [عرض]
```

Refused and cancelled ones are read on the employee's record.

**On the employee's record:** «إنهاء الخدمة» opens the form, which shows the
handover list before anything is sent. While one is open, a line at the top says
its state and last day, to holders of the permission. For someone who has left,
«إعادة إلى العمل». «فترات العمل» shows once there is more than one.

**For المدير العام:** the request in «الموافقات», opening the record with the
handover list and «موافقة» or «رفض».

**The app:** its general approval screen already shows a request of an unknown
kind with its title, summary, موافقة and رفض. ⚙️ So nothing is built there; the
reason and the last day are on it, and the note and the list are on the dashboard.

**Building order**, each with its own plan:

1. **Backend, ending:** the record, the approval, the unit, the handover list,
   closing, reminders, the two fields leaving the form, those with no record.
2. **Backend, returning:** periods, and what attendance, evaluations, postings,
   contracts and the import do with a second one.
3. **Dashboard:** the page, the form, the record, the approval, the return.

The two fields leave the form in the server and the dashboard together, so they
are deployed together. The migration also runs on MySQL 8 and MariaDB before
anything is merged.

What the tests must prove, beyond the ordinary paths:

- Nothing about the employee changes before approval, nor after a refusal.
- The last day, the minute it ends, and a night shift that runs past it, each in
  company time; a missed run; an approval that comes after the last day.
- No path ends someone's service without المدير العام but a death, a transfer, or
  المدير العام recording it: not the employee form, not the import, and not by
  reassigning the step.
- Closing is all or nothing, happens once when two runs meet, and one failure
  leaves the others closed.
- A manager's record is refused without a choice; the choice waits for closing;
  a named manager who can no longer take it leaves the post empty and HR told.
- Someone leaving cannot be made a manager, nor named as the next one.
- Each handover line, for someone with one of each and for someone with none.
- The employee's own answers from the server hold neither the last day nor the
  reason, and a holder of the permission cannot find them for themself, in the
  approvals and the audit log included.
- A return keeps every earlier row as it was; the days between are neither
  absence nor evaluated; the old open contract is not in force.
- Correcting `hire_date` after a return leaves the first period alone, and editing
  someone who has left opens no new posting.
- The import still leaves a former employee untouched, and points to «إعادة إلى
  العمل».

---

## 14. Calls worth checking

1. **With no decision by the last day, the person keeps their access** (§4.2).
   Closing without المدير العام would break H14. HR can suspend them meanwhile.
2. **HR may cancel one المدير العام approved,** before closing, and they are told
   (§4.2). It keeps an employee, so it asks for no second approval.
3. **The employee is told nothing by the system** (§8), and the manager is not
   told the reason.
4. **The status can no longer be changed to or from منتهي الخدمة in the employee
   form** (§9).
5. **If the next manager cannot take the unit on the day, the service is closed
   anyway** and the post left empty (§5).
6. **Returning needs no approval,** and the account waits for whoever manages
   accounts (§10).
7. **المدير العام's own service waits for a new one to be appointed** (§4.3).
8. **The 216 former employees are not entered** (§1.2). Most have no last day.

**Still needed from HR.** None of it holds up the building:

- whether seniority counts from the return or from the first hiring (H17);
- who holds `hr.separations.manage`;
- the names of the sister companies, if they want a list to pick from instead of
  typing. The workbook has صلد and أصل.

---

## 15. Decided while planning and building part 1 (2026-12-31)

Approved with the plan; ★ marks what the plan asked to be checked.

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

And while building:

- Counts stand beside `meta`, as on the contracts page.
- The last day of someone who has already left may not be put in the future.
- HR's own attendance grid, opened on oneself, goes on past the last day as
  `/api/me` does, so it does not tell them either.
- The night shift is judged by the shift of the last day itself, not by whether
  someone checked in.
- **From the independent review (2026-12-31).** Someone who has left is given no
  unit either, and a deleted unit restored after they left comes back with none. A
  guard's exchange is refused when it is decided, not when it is asked for, if he
  leaves before the end of the duty he would take. Whoever names themself as a
  manager while leaving is let through, since the refusal would tell them: closing
  leaves the post empty. Nobody deletes their own employee record. The approval's
  rows in the audit log need `hr.separations.manage` as the record's do.

## 16. Decided while planning and building part 2, the return (2026-12-31)

Approved with the plan; ★ marks what the plan asked to be checked.

- **R1 ★ — What was still theirs is theirs again:** their work schedule, tasks and approvals nobody moved, and approved leave with days after the return. A series that stopped stays stopped. The form names the schedule they would come back to. *Cost if wrong:* a guard is back on the old cycle until HR changes it.
- **R2 ★ — Days count from the return date, as after a hiring.** With a date in the past, scheduled days without a check-in are absences until HR excuses them, a closing by mistake put right days later included.
- **R3 ★ — A task that fell due between the two periods counts in no evaluation,** monthly board or task statistic. It stays on the person's list.
- **R4 ★ — With no contract since the return they show as «بلا عقد»,** not «عقده منتهٍ»; whoever's employment type needs none shows nothing.
- **R5 ★ — After a return, the first period's first day can no longer be corrected.** If HR counts seniority from the first hiring (H17), piece 10 may need it.
- **R6 — The unit is required;** title, grade and employment type are kept when left out. The grade needs `hr.employees.viewSalary` over both units, and the new unit must be in the caller's scope.
- **R7 — `hire_date` may not be emptied after a return,** and stays after the previous period's last day.
- **R8 — While someone is منتهي الخدمة, correcting `hire_date` moves the record's `starts_on`.** Part 1 left it frozen.
- **R9 — Correcting an earlier period's last day changes that period alone,** and it stays before the next one begins.
- **R10 — The import never writes `hire_date` for someone who has returned,** and says so when the workbook's differs.
- **R11 — Postings past the last day give way to the return.** A late approval can leave them (S11). They are ended on the last day, or removed if they began after it. As planned, the return had to wait until after them, which refused the day after the last day and, for someone entered as already gone, their true return date. *Cost if wrong:* a posting recorded after the last day leaves the list; it stays in the audit log.
- **R12 — Nobody is notified of a return.** Who did it and when is in the audit log.

And while building:

- Attendance recorded on a day between two periods still shows on its day, but makes
  nobody late: that day has no shift.
- Someone who returned and whose record was then deleted counts only for the period
  that ended: a deletion is no last day, as everywhere else.
- The import does not restore a deleted employee whose leaving is on record. It
  would bring them back at work with the ended period running on.
- **From the independent review (2026-12-31).** A guard back in the middle of a
  72-hour duty has their check-in dated to its first day, before the return; the
  duty is read whole, so the days they stood are not absences, and a last duty
  reads the same after a return as before it. A renewal recorded before the
  service was closed is of the ended period, though it was to begin later; what
  tells is when it was recorded. R11 above is as the review changed it.

---

## 17. Decided while planning and building part 3, the dashboard (2026-12-31)

Plan: `docs/superpowers/plans/2026-12-31-end-of-service-dashboard.md` in
`../erp-dashboard`. The first six were approved with it.

- **D1 — A record has a page of its own.** المدير العام may not open an employee's
  file. The approval, the notifications, the audit log and HR's list all open it.
- **D2 — «فترات العمل» holds the periods and the records.** It shows once there is
  a second period, and to HR once there is any record: a refused or cancelled one
  is read there.
- **D3 — The form says what saving will do** before it is saved: sent, approved at
  once, or ended now.
- **D4 — HR stops one with «إلغاء إنهاء الخدمة» alone.** The approval's own «سحب»
  would do the same and is not drawn.
- **D5 — The employee form offers منتهي الخدمة only when adding someone** who had
  already left. A last day left by the old form can be cleared, not changed.
- **D6 — After a return the window stays,** to say that the account is still
  disabled, with a link to it for whoever may enable it.
- **D7 — The employee form sends the status only when it was changed.** A service
  that closed behind an open form is not undone, and the save is not refused.
- **D8 — A leftover last day does not start a new ending.** The form opens with no
  day for someone at work, and with the day known for someone who has left.
- **D9 — A period of work is told in years, months and days, its last day
  counted.** A contract's length is told in months, as HR writes it.
- **D10 — A failure to read someone's end of service is said on their file,** with
  a retry; a refusal is not, since most readers may not know why.
