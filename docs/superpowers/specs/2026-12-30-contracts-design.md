# Contracts (العقود) — design

> **Status: approved by the owner (2026-12-30).** The backend (§14) and the
> dashboard (§15) were built and merged the same day; the app (§16) was built
> after them, on its branch `contracts-app`, and is not merged.
> Piece 2 of the HR module's ten. Source of the decisions:
> [`DECISION_ROUND_HR.md`](../../DECISION_ROUND_HR.md) (H9…H12, and "the round
> §ل"), and the owner's choice of 2026-12-30 that HR records a contract (§3).
> Points marked ⚙️ are the designer's calls, not the owner's answers; §13 lists
> the ones worth checking.

---

## 1. Intent

**What it is for.** HR knows whose contract ends and when, early enough to
decide, and nobody works for months on an ended contract without anyone
noticing. This is the designer's reading; the round does not state it.

**Who it is for.** HR, who records and renews; the direct manager, who is asked
for an opinion; every employee, who sees their own contract.

### 1.1 Goals

1. Every contract has its kind, its first day and, unless open, its last day.
2. HR sees in one place what ends soon, what has ended, and who has no contract.
3. The manager's opinion on a renewal reaches HR in the system, in time.
4. A renewal never overwrites the contract before it.

### 1.2 Non-goals

- **Ending someone's service**, whether or not their contract ended: piece 3.
- Writing the contract's text or sending it to be signed: the Documents module
  does both already.
- Pay. It stays on the employee's record; payroll is piece 10.
- An approval step for a renewal: the signed contract is the approval (§13).
- Counts on HR's home page and export to Excel: piece 5.
- Contracts with clients and suppliers: not HR's.

### 1.3 Anti-goals

- **A late entry that harms the employee.** Nothing here disables an account,
  changes a status or stops attendance (H11).
- **A contract that looks covered but reminds nobody** (§5, §6).

---

## 2. What exists today

- `employees.employment_type`: متعاقد، يحتاج تثبيت، جماعة، مثبت, or empty. No
  contract dates anywhere.
- The paper type **عقد العمل** on the record. HR can upload one, and a contract
  sent through Documents is filed as one when the employee signs or refuses it.
  Reading it needs `hr.employees.viewSalary`, since its text states the pay.
- In the app, «الملف الوظيفي» shows «العقد» as «ستتوفر قريباً».
- **HR's sheet `نموذج العقود`** has twenty numbered lines and **nine filled**,
  not about twenty as H12 says. Three have both dates, and all three ended by
  February 2025. So every current contract is new entry.
- In that sheet «قصير» is 3 months and «طويل» is 12. The «نقل» lines have no
  length or dates and say «متابعة مع الديوان المركزي», and the workbook has a
  sheet of transfers between public bodies. So «نقل» looks like someone
  transferred from another body. ⏳ HR confirms.

---

## 3. Approaches

| | | |
|---|---|---|
| **1 — chosen** | **HR records the contract:** kind, dates, and the signed copy uploaded or picked from the record | Covers paper contracts and everyone already employed. HR types the dates |
| 2 | The contract starts when the employee signs it in the app | Always signed, but current contracts need a second way in, and an unanswered one leaves no contract |
| 3 | Start and end dates on the paper عقد العمل | Least to build, but no contract without a scan, and only holders of `viewSalary` could see an end date |

---

## 4. A contract

| Field | |
|---|---|
| Kind «نوع العقد» | see below |
| First day | required |
| Last day | by kind |
| Signed copy | optional: one paper of type عقد العمل (§4.3) |
| Note | optional, for HR only |

| Kind | Last day | The form proposes |
|---|---|---|
| قصير | required | 3 months after the first day |
| طويل | required | 12 months after the first day |
| نقل | optional | — |
| مفتوح | none | — |

- ⚙️ HR picks the kind; the system does not work it out from the length, so a
  six-month contract is whichever HR says.
- The server serves the kinds and what each asks, so one HR adds (H9) reaches
  the clients without a release.
- A contract is valid **through** its last day and has ended from the next day,
  in company time.

### 4.1 One person's contracts

A person's contracts stand in order of their first day, and **two are never in
force on the same day.** So the one before is the one a contract renews; the
order says it and no link is stored.

- **Renewing** is recording the next contract. The form proposes the old last
  day as the new first day, which is how HR's sheet writes periods (11 February
  to 11 May). The older contract then counts to the day before.
- **Replacing early,** such as an open contract for someone just made مثبت, is
  the same: a contract also ends the day before the next one starts. ⚙️ When
  that shortens a contract by more than its last day, the form says so, for
  example «سينتهي العقد الحالي في 2027-03-14 بدل 2027-06-30», and the server
  refuses (**422**) until HR confirms it.
- The date in the signed contract is always kept; the shorter one is worked out,
  never stored. Removing the newer contract therefore gives the older one its
  last day back.
- Two contracts of one person cannot start on the same day: **422**.
- Older contracts may be entered afterwards, under the same rules.
- ⚙️ A gap between two contracts, or a first day before the hire date, is
  allowed and the form points it out. Several hire dates are known only by year.

### 4.2 Correcting and removing

HR may correct any field, under the rules of §4.1 and §5, and may remove a
contract entered by mistake, giving a reason. Removal is a soft delete. Both are in the audit log.

### 4.3 The signed copy

- HR uploads a scan (PDF, JPG or PNG, up to 10 MB), or picks a paper of type
  عقد العمل already on that employee's record, such as one signed in the app.
  An uploaded scan becomes an ordinary paper on the record, so there is one
  place that holds it.
- A paper belongs to one contract at most. A document the employee refused to
  sign cannot be picked.
- Attaching needs `viewSalary` over the employee, as reading does. Someone
  without it still records the dates.
- If HR replaces that paper on the record, the contract follows the current
  copy. If it is removed, the contract stands and shows «بلا نسخة موقعة». While
  linked, its type cannot be changed.
- ⚙️ The type عقد العمل stops taking an expiry date in the papers' form, and the
  papers' reminders skip it. Otherwise one contract would be reminded twice,
  perhaps with two dates.

---

## 5. Who should have one

| Employment type | Contract (H9) |
|---|---|
| متعاقد | required, **with a last day** |
| مثبت | required; normally مفتوح |
| يحتاج تثبيت، جماعة | optional |
| empty ⚙️ | required, since nobody has said otherwise |

Each current employee has one state, worked out when read and never stored:

| State | When |
|---|---|
| سارٍ | a contract is in force |
| ينتهي قريباً | it is in force, its last day is 60 days away or less, and no later one is recorded |
| منتهٍ «عقده منتهٍ» | the last one has ended and no later one is recorded |
| لم يبدأ بعد | the only one, or the next one after a gap, starts later |
| بلا عقد | one is required and none is recorded |

- A contract with no last day, مفتوح or نقل, does not satisfy متعاقد: recording
  it is refused (**422**). If someone who has one is changed to متعاقد, they show
  as **بلا عقد** with the line «عقده بلا تاريخ نهاية ونوع توظيفه متعاقد».
- Someone for whom it is optional, and who has none, is in no list.
- Recording a contract does not change the employment type, nor the reverse.
- Whoever has left is in no list and gets no reminder. A suspended employee
  still counts: they are employed.

---

## 6. Reminders

Every morning at 08:00 company time, `hr:contracts-daily`, for the last contract
of each current employee, when it has a last day:

| To | When | Says |
|---|---|---|
| HR | mornings on which one reaches 60 days or 30 days, or has just ended ⚙️ | how many end within 60 days, and how many have ended |
| The direct manager | once, at 30 days | who, the date, and that their opinion is wanted |
| The employee | once, at 30 days | the date |

- HR here is everyone holding the permission (§8), counting whom they may see.
- "At 30 days" means 30 days left or less and not yet ended, so a missed morning
  is made up the next, and a contract recorded with 20 days left is reminded
  once. One entered after it ended is counted for HR and reminds nobody else.
- A renewal recorded in time stops them all. Changing the last day starts them
  again.
- ⚙️ When a renewal is recorded for an employee who was told theirs was ending,
  they are told at once that it was renewed.
- The manager is found as the approvals find one: the head of the unit, or the
  next one up if that post is vacant or is the employee's own.
- A reminder is marked before it is sent: a failure can lose one but never
  repeats it every morning.

---

## 7. The manager's opinion

From 30 days before the last day until a renewal is recorded or the employee
leaves, the direct manager sees the contract in «تجديد العقود» and answers
**«أنصح بالتجديد»** or **«لا أنصح بالتجديد»**, with a note. ⚙️ The note is
required for the second.

- **It is advice.** HR can renew without it or against it.
- The manager may change it until then. If the manager changes, the new one sees
  the contract too and may answer; the last answer stands, with its author's
  name and date.
- The manager sees the name, job title, unit, kind and dates. **Not the signed
  copy and not the pay** (the round §ل.1).
- **The employee never sees it,** nor that it was asked for. HR sees it beside
  the contract. ⚙️ **A holder of the permission does not see the opinion or the
  note on their own contract** either, on any screen or in the audit log, the
  administrator included.
- An employee with no manager above them has nobody asked, and HR's page says
  «لا مدير فوقه».
- ⚙️ HR gets no message for each answer; the page shows it.

---

## 8. Permissions

**One new permission: `hr.contracts.manage` — «إدارة عقود الموظفين».** It
records, corrects, removes, and reads the page, the notes and the opinions. It is
row-scoped like the employee family and given to no role automatically.

- ⚙️ **Nobody records, corrects or removes their own contract,** the
  administrator included, as with papers. So it needs at least two holders.
- Reading kind and dates on the employee's record needs what the employment type
  needs today: `hr.employees.view` and scope. The note and the opinion need the
  new permission, in the audit log too.
- The signed copy keeps its gate, `viewSalary`.
- The manager's opinion needs no permission: the server checks that the caller
  is that employee's direct manager. Anyone else gets **404**.
- The employee reads their own contracts and signed copies, not the note.

---

## 9. Data

**`employee_contracts`** (new): `employee_id`, `kind` (short 1, long 2, transfer
3, open 4), `starts_on`, `ends_on` (nullable), `employee_document_id` (nullable),
`note` (nullable), `recorded_by` (nullable), `advice` (nullable: renew 1, do not
2), `advice_note`, `advised_by` (an employee), `advised_at`,
`hr_60_notified_at`, `notified_30_at`, `ended_notified_at`, `removal_reason`,
timestamps, `deleted_at`. Indexed on `(employee_id, starts_on)` and `ends_on`.

- A person's contracts are written one at a time, under a lock on the employee,
  so two at once cannot both take the same days.
- That a paper belongs to one contract is checked under the same lock; removed
  contracts do not hold their paper.
- Nullable timestamps only, but the framework's own: MariaDB rewrites others.

Nothing changes for existing rows, and the migration creates no contract.

---

## 10. Endpoints

| | Endpoint | Who |
|---|---|---|
| GET | `/api/hr/employees/{employee}/contracts` | `hr.employees.view`, scope |
| POST | `/api/hr/employees/{employee}/contracts` | manage; with `file` or `employee_document_id`, or neither |
| PATCH, DELETE | `/api/hr/employees/{employee}/contracts/{contract}` | manage |
| POST | `/api/hr/employees/{employee}/contracts/{contract}/copy` | manage; `file` or `employee_document_id` |
| GET | `/api/hr/contracts` | manage; one row an employee, with the counts of each state; filters: state, unit, kind, without a copy, name or number |
| GET | `/api/me/contracts` | self |
| GET | `/api/me/contract-renewals` | the direct manager: what waits, and what they answered |
| PUT | `/api/me/contract-renewals/{contract}` | the direct manager |

- Signed copies are read through the papers' own file endpoints, for HR and for
  the employee; there is no second way to a contract's file.
- `GET /api/me/summary` gains how many renewals wait for the caller's opinion.
- Notification types: `contract.expiring` and `contract.renewed` (employee),
  `contract.opinion_wanted` (manager), `contracts.expiring` (HR).

---

## 11. Screens

### 11.1 Dashboard

**A page «العقود»** under الموارد البشرية, with tabs, each with its count:

```
العقود      [ تنتهي قريباً 7 ] [ منتهية 2 ] [ بلا عقد 164 ] [ الكل ]

الموظف           النوع     ينتهي          رأي المدير              النسخة
أحمد …           طويل      بعد 21 يوماً    أنصح بالتجديد           موقعة      [تجديد]
سعاد …           قصير      بعد 44 يوماً    يُطلب قبل 30 يوماً       بلا نسخة   [تجديد]
```

On **بلا عقد**, saving one opens the form for the next person, since on the first
day that is nearly everyone.

**A tab «العقود» on the employee's record:** the contract in force with its state
and the opinion, then the earlier ones, with «تسجيل عقد» or «تجديد», «تعديل»,
«حذف», and the copy's «عرض» or «إرفاق».

**For managers, «تجديد العقود»,** shown to whoever manages a unit: what waits for
their opinion, then what they answered.

### 11.2 The employee app

- **«العقد»** in «الملف الوظيفي» opens. The row says «ينتهي 30 حزيران 2027»,
  «مفتوح», «انتهى …» or «لم يُسجَّل بعد» (the rest is in §16). Inside: the current
  contract with «عرض النسخة», one that has not started, then the earlier ones. When it has ended:
  «انتهى عقدك في … راجع الموارد البشرية.»
- **For managers, «تجديد العقود»:** a line on the home screen while any waits,
  and the notification, both open the list. Answering needs a connection.

---

## 12. Building order and tests

1. **Backend:** contracts, the page's states, the copy, the opinion, the daily
   command, API documentation and Postman.
2. **Dashboard:** the page and the record's tab, then the manager's page.
3. **App:** «العقد», then «تجديد العقود».
4. **Import (H12), only if HR says it can fill the dates before the import:**
   three optional columns, `نوع العقد`، `تاريخ بدء التعاقد`، `تاريخ انتهاء
   العقد`, with the words of HR's own sheet. ⚙️ It creates a contract only for
   someone who has none and never changes one, so running it again cannot undo a
   renewal.

Each has its own plan. The migration also runs on MySQL 8 and MariaDB before
anything is merged.

What the tests must prove, beyond the ordinary paths:

- No two contracts of a person are in force on one day, also when two are
  recorded at the same moment.
- Removing a renewal gives the older contract its last day and its state back.
- The day before the last day, that day, and the day after, each in company time.
- Each reminder goes once: after a missed morning, for one recorded late, and
  not at all when renewed, when the employee left, or for an older contract.
- An ended contract changes no status, account or attendance.
- Nobody sees another unit's contracts, a copy without `viewSalary`, or the note
  and the opinion without the permission, in the audit log included.
- The employee's answer from the server holds neither the note nor the opinion,
  and a holder of the permission cannot find them for their own contract.
- Someone who is not the direct manager can neither see nor answer.
- Nobody records their own.
- A failed save leaves no file and no paper behind.

---

## 13. Calls worth checking

1. **HR renews with no approval step** (§1.2). The company's signature is on the
   contract itself. H14 asks the المدير العام to approve ending someone's
   service, and nothing was decided about renewing.
2. **Managers with `hr.employees.view` see their unit's contract dates** (§8),
   but never the copy or the pay.
3. **Someone with no employment type counts as needing a contract** (§5).
4. **Nobody records their own contract,** so two people need the permission (§8).
5. **The employee is told when theirs is renewed,** if they had been told it was
   ending (§6).
6. **HR is also told once a contract has ended** (§6). H10 names only 60 and 30.
7. **عقد العمل no longer takes an expiry date as a paper** (§4.3).

**Still needed from HR.** None of it holds up building steps 1 to 3:

- whether قصير، طويل، نقل and مفتوح are all the kinds, and what نقل means (H9);
- whether it can fill the current contracts' dates before the import (H12);
- who holds `hr.contracts.manage`.

---

## 14. What building the backend settled

- **The own-contract rule is in the service,** as for papers: the administrator
  passes every policy, and it holds for them too.
- **Ending another contract sooner is confirmed by a field.** A write that brings
  another contract's last day forward by more than one day, or gives an open one
  a last day, answers **422** on `confirm_shortening` with the sentence to show;
  sent again with it `true`, it goes through. One day is the ordinary renewal of
  §4.1. A last day corrected on the contract itself is not asked about: HR typed
  it on purpose.
- **«متعاقد» needs a last day on the latest contract only,** so an old open one
  can still be entered. Someone with no employment type may have either.
- **The note is redacted in the audit trail, and the opinion is not in it at
  all,** beyond who gave one and when: the trail does not know whose record a row
  is, so its reader could be the person the opinion is about, and the names of
  the changed columns alone would tell a refusal, which needs a reason, from the
  rest. An earlier opinion cannot be read back once changed.
- **The audit values of the rest need `hr.employees.view`,** the permission that
  reads kinds and dates (§8). The reason a contract was removed is among them.
- **The link to a copy moves with the copy.** Replacing the linked paper points
  the contract at the new one; removing it points back at the one it replaced.
  The type of a linked paper cannot be changed.
- **عقد العمل takes no expiry date,** and the server says so with `has_expiry`. A
  date already stored on one is ignored, not deleted.
- **The list is worked out in memory, then paged:** no state is stored.
- **A contract that has not started is neither reminded nor open for an
  opinion,** so the messages agree with the page, which calls it «لم يبدأ بعد».
- **A manager's list is worked out when read,** from the direct manager's own
  rule, which climbs past a vacant post. Nothing stores who was asked. An answer
  after the renewal is refused with **409**.
- **Each reminder's date is written past the audit trail, just before its
  message:** a failure loses that one alone, and never repeats it every morning.
- **A message that fails after a renewal is recorded takes nothing back:** the
  contract and its signed copy stay.

---

## 15. What building the dashboard settled

Plan `erp-dashboard/docs/superpowers/plans/2026-12-30-contracts-dashboard.md`.

- **One form records, renews and corrects,** and reads the record when it opens:
  with a contract already there it proposes the renewal and names the last
  contract, so one a colleague has just recorded is seen.
- **The server gives the list of kinds with the page, and the hire date with a
  record's contracts,** so the dashboard keeps no list of its own.
- **The last day is proposed until someone types one.** The length always
  shows; a gap, a start before the hire date and a first contract
  that has not begun yet are pointed out, never refused.
- **A yes to shortening covers the dates it was given for.** Changing the kind or
  a date asks again.
- **«بلا عقد» goes on to the next person,** or past one with «التالي دون حفظ»,
  through every page, whoever a colleague's saving has moved included.
- **«تجديد العقود» follows whoever manages an active unit,** as the tasks' and
  the evaluation's screens do; the server lists whose manager they are.
- **A manager's form never starts from another manager's opinion.** The card
  shows whose it is; saving puts the reader's own in its place.
- **What the reader may not see is not mentioned at all,** not even as missing.

---

## 16. What building the app settled

Plan `alraqi-erp-app/docs/superpowers/plans/2026-12-30-contracts-app.md`.

- **A renewal already recorded is on the row too:** «ينتهي …، ويليه عقد آخر». The
  end alone would worry someone whose next contract is ready.
- **Someone who needs no contract and has none has nothing on the row,** and reads
  «لا عقد مسجَّل لك.» inside: «لم يُسجَّل بعد» would say one is owed.
- **The one day an ordinary renewal takes off the older contract is not shown to
  the employee.** One cut short by more says «انتهى فعلياً في … لبدء العقد
  التالي.».
- **The signed copy opens as any of the employee's papers does (API §17.5),** in the
  app, with no sharing.
- **A manager's form starts from their own earlier opinion only,** as on the
  dashboard. The app reads whose it is from `employee_id` in `/auth/me`; a phone
  that has not read it yet starts empty.
- **An opinion whose answer was lost may be saved again,** since the call replaces
  the one before. If the contract has left the list meanwhile the form closes and
  says «لم يعد هذا العقد ينتظر رأيك.».
- **The home's line goes once every opinion is given.** The manager then changes
  one from the notification or on the dashboard.
- **A contract only the manager before answered waits for the new one** (owner,
  2026-12-30). The reminder went to the one before, so the new manager had no way
  to it on the phone. The home's count, and the lists of the app and the
  dashboard, now have it among those that wait, with the earlier opinion as
  «رأي سابق: …»; HR goes on seeing that one until the new manager answers. No
  second notification is sent.
